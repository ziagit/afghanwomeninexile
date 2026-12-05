<?php

namespace App\Services;

use App\Jobs\ShareToFacebook;
use App\Models\News;
use App\Support\NewsBanner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

// Coordinates the automated news desk: decides whether a post time is due, drafts a story via
// Gemini, rejects anything that fails the quality checks or the independent fact-check, then
// publishes it as a website News item and shares it to the organization's Facebook Page.
class AutomatedNewsPublisher
{
    private const REJECTED_URLS_CACHE_KEY = 'automated-news:rejected-urls';

    // Days after Monday, for NEWS_POST_DAYS values such as "mon,wed,fri".
    private const WEEKDAYS = ['mon' => 0, 'tue' => 1, 'wed' => 2, 'thu' => 3, 'fri' => 4, 'sat' => 5, 'sun' => 6];

    // Stock phrases that make text read as machine-written; two or more fail the draft.
    private const STOCK_PHRASES = [
        'in a world where', 'delve', 'tapestry', 'testament to', 'navigate the complexities', 'navigating the complexities',
        'underscores', 'sheds light', 'shed light on', 'it is worth noting', 'plays a crucial role', "in today's",
        'multifaceted', 'a stark reminder', 'amid growing concerns', 'in conclusion', 'the road ahead', 'only time will tell',
    ];

    public function __construct(
        private readonly GeminiNewsEditor $editor,
        private readonly SourceImageDownloader $images,
        private readonly SourceArticleReader $reader,
    ) {
    }

    /**
     * Research, check, publish on the website, and optionally share to Facebook.
     * $force skips the post-time schedule but never the quality checks or fact-check.
     *
     * @return array{
     *     status: 'published'|'not_due'|'not_found'|'rejected',
     *     news: News|null,
     *     facebook: 'shared'|'queued'|'skipped'|'not_configured'|'failed',
     *     reason?: string,
     *     provider?: string|null,
     *     title?: string,
     *     issues?: array<int, string>
     * }
     */
    public function publish(bool $shareToFacebook = true, bool $syncFacebook = false, bool $force = false): array
    {
        if (! $force && ($reason = $this->notDueReason()) !== null) {
            return ['status' => 'not_due', 'reason' => $reason, 'news' => null, 'facebook' => 'skipped'];
        }

        $prepared = $this->prepare();

        if ($prepared['status'] !== 'approved') {
            return [...$prepared, 'news' => null, 'facebook' => 'skipped'];
        }

        $draft = $prepared['draft'];
        $imagePath = $this->images->downloadFromSources(
            $draft['sources'],
            $draft['image_candidates'] ?? [],
        );

        $news = News::create([
            'title' => $draft['title'],
            'title_fa' => $draft['title_fa'],
            'summary' => $draft['summary'],
            'summary_fa' => $draft['summary_fa'],
            'body' => $draft['body'],
            'body_fa' => $draft['body_fa'],
            'sources' => $draft['sources'],
            'hashtags' => $draft['hashtags'],
            'image' => $imagePath,
            'is_automated' => true,
            'fact_check' => $prepared['fact_check'],
            'published_at' => today(),
        ]);

        $this->drawBanners($news);

        $facebookStatus = $this->share($news, $shareToFacebook, $syncFacebook);

        return [
            'status' => 'published',
            'provider' => $prepared['provider'],
            'news' => $news->fresh(),
            'facebook' => $facebookStatus,
        ];
    }

    /**
     * Draft a story and run every check on it without saving or sharing anything.
     *
     * @return array{
     *     status: 'approved'|'not_found'|'rejected',
     *     provider?: string|null,
     *     title?: string,
     *     draft?: array<string, mixed>,
     *     issues?: array<int, string>,
     *     fact_check?: array<string, mixed>
     * }
     */
    public function prepare(): array
    {
        $recent = News::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->orderByDesc('id')
            ->get(['title', 'sources']);

        $recentTitles = $recent->pluck('title')->filter()->values()->all();
        $usedUrls = $recent->flatMap(static fn (News $news): array => array_column($news->credibleSources(), 'url'))->all();

        $draft = $this->editor->draftTopStory($recentTitles, [...$usedUrls, ...$this->recentlyRejectedUrls()]);

        if ($draft === null) {
            return ['status' => 'not_found'];
        }

        $issues = $this->qualityIssues($draft, $recentTitles, $usedUrls);
        if ($issues !== []) {
            return $this->reject($draft, $issues);
        }

        [$draft, $evidence] = $this->collectEvidence($draft);
        if ($draft['sources'] === []) {
            return $this->reject($draft, ['None of the cited sources resolved to an approved news site.']);
        }

        $check = $this->editor->factCheck($draft, $evidence);
        $issues = $this->factCheckIssues($check);
        $revised = false;

        // One correction round: the editor fixes what was flagged, then the whole draft is checked again.
        if ($issues !== [] && $check['issues'] !== [] && $evidence !== []) {
            $corrected = $this->editor->revise($draft, $check['issues'], $evidence);

            if ($corrected !== null && $this->qualityIssues($corrected, $recentTitles, $usedUrls) === []) {
                $draft = $corrected;
                $check = $this->editor->factCheck($draft, $evidence);
                $issues = $this->factCheckIssues($check);
                $revised = true;
            }
        }

        if ($issues !== []) {
            return $this->reject($draft, $issues, $check);
        }

        return [
            'status' => 'approved',
            'provider' => $draft['provider'] ?? null,
            'title' => $draft['title'],
            'draft' => $draft,
            'fact_check' => [
                'confidence' => $check['confidence'],
                'provider' => $check['provider'],
                'revised' => $revised,
                'sources_checked' => array_column($evidence, 'url'),
                'checked_at' => now('UTC')->toIso8601String(),
            ],
        ];
    }

    /**
     * @param  array{approved: bool, confidence: int, issues: array<int, string>}  $check
     * @return array<int, string>  Empty when the fact-check passes.
     */
    private function factCheckIssues(array $check): array
    {
        $minConfidence = (int) config('mawie.automated_news.min_fact_check_confidence', 90);

        if ($check['issues'] !== []) {
            return $check['issues'];
        }

        if (! $check['approved'] || $check['confidence'] < $minConfidence) {
            return ["Fact-check confidence {$check['confidence']} is below the required {$minConfidence}."];
        }

        return [];
    }

    /**
     * Why no story should be published right now, or null when a post time is due.
     */
    public function notDueReason(): ?string
    {
        $now = now('UTC');
        $weekStart = $now->copy()->startOfWeek(Carbon::MONDAY);
        $slots = $this->weeklySlots($weekStart);

        $automatedThisWeek = News::query()
            ->where('is_automated', true)
            ->where('created_at', '>=', $weekStart)
            ->count();

        if ($automatedThisWeek >= $slots->count()) {
            return "All {$slots->count()} automated stories for this week are already published.";
        }

        $dueSlots = $slots->filter(static fn (Carbon $slot): bool => $slot->lte($now))->count();
        if ($automatedThisWeek >= $dueSlots) {
            return 'The next post time is ' . $slots[$automatedThisWeek]->format('l H:i') . ' UTC.';
        }

        $minHours = (int) config('mawie.automated_news.min_hours_between_posts', 24);
        $lastPostedAt = News::query()->where('is_automated', true)->max('created_at');

        if ($lastPostedAt !== null && Carbon::parse($lastPostedAt, 'UTC')->gt($now->copy()->subHours($minHours))) {
            return 'The last automated story went out at ' . Carbon::parse($lastPostedAt, 'UTC')->format('H:i') . " UTC; waiting at least {$minHours} hours between stories.";
        }

        return null;
    }

    /**
     * This week's post times (UTC): every configured post time on every configured post day, in order.
     *
     * @return Collection<int, Carbon>
     */
    private function weeklySlots(Carbon $weekStart): Collection
    {
        $days = collect(config('mawie.automated_news.post_days', []))
            ->map(static fn ($day): ?int => self::WEEKDAYS[strtolower(substr(trim((string) $day), 0, 3))] ?? null)
            ->filter(static fn (?int $day): bool => $day !== null)
            ->unique();

        $times = collect(config('mawie.automated_news.post_times', []))
            ->filter(static fn ($time): bool => is_string($time) && preg_match('/^\d{1,2}:\d{2}$/', $time) === 1);

        return ($days->isEmpty() ? collect([0, 2, 4]) : $days)
            ->crossJoin($times->isEmpty() ? ['11:00'] : $times->all())
            ->map(static fn (array $slot): Carbon => $weekStart->copy()->addDays($slot[0])->setTimeFromTimeString($slot[1]))
            ->sort()
            ->values();
    }

    /**
     * Checks that need no AI: completeness, topic, language, duplicates and machine-sounding text.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<int, string>  $recentTitles
     * @param  array<int, string>  $usedUrls
     * @return array<int, string>
     */
    private function qualityIssues(array $draft, array $recentTitles, array $usedUrls): array
    {
        $issues = [];
        $body = (string) $draft['body'];
        $text = $draft['title'] . "\n" . $body;

        $minWords = (int) config('mawie.automated_news.min_words', 200);
        $words = str_word_count(preg_replace('/^#{1,4}\s+.*$/mu', '', $body) ?? $body);
        if ($words < $minWords) {
            $issues[] = "The English article is only {$words} words (minimum {$minWords}).";
        }

        if (blank($draft['title_fa']) || blank($draft['body_fa'])) {
            $issues[] = 'The Dari headline or article is missing.';
        } elseif ($this->arabicScriptShare($draft['title_fa'] . ' ' . $draft['body_fa']) < 0.6) {
            $issues[] = 'The Dari text is not written in Dari script.';
        }

        if (! preg_match(VerifiedNewsFeed::AFGHAN_PATTERN, $text) || ! preg_match(VerifiedNewsFeed::WOMEN_PATTERN, $text)) {
            $issues[] = 'The story is not clearly about Afghan women or girls.';
        }

        if (preg_match('#https?://\S+|\[[^\]]*\]|\bas an ai\b|\blanguage model\b|lorem ipsum#iu', $body, $match)) {
            $issues[] = 'The article contains a raw link, placeholder, or AI self-reference: "' . $match[0] . '".';
        }

        $lower = mb_strtolower($body);
        $stock = array_values(array_filter(self::STOCK_PHRASES, static fn (string $phrase): bool => str_contains($lower, $phrase)));
        if (count($stock) >= 2) {
            $issues[] = 'The article reads as machine-written (uses: ' . implode(', ', $stock) . ').';
        }

        $used = array_fill_keys(array_map(static fn (string $url): string => strtolower(rtrim($url, '/')), $usedUrls), true);
        foreach ($draft['sources'] as $source) {
            if (isset($used[strtolower(rtrim($source['url'], '/'))])) {
                $issues[] = 'This source article was already covered: ' . $source['url'];
            }
        }

        foreach ($recentTitles as $recentTitle) {
            if ($this->titleSimilarity($draft['title'], $recentTitle) >= 0.6) {
                $issues[] = 'The headline is too close to a recent story: "' . $recentTitle . '".';
                break;
            }
        }

        return $issues;
    }

    /**
     * Read each cited article, keep only sources that resolve to an approved site, and swap
     * Google redirect links for the real article URL.
     *
     * @param  array<string, mixed>  $draft
     * @return array{0: array<string, mixed>, 1: array<int, array{url: string, title: string, text: string}>}
     */
    private function collectEvidence(array $draft): array
    {
        $feedEvidence = $draft['feed_evidence'] ?? [];
        $sources = [];
        $evidence = [];

        foreach (array_slice($draft['sources'], 0, 5) as $source) {
            $url = $source['url'];
            $text = $feedEvidence[$url] ?? '';
            $verified = $text !== '';

            if (! $verified || mb_strlen($text) < 800) {
                $page = $this->reader->read($url);
                if ($page !== null && $this->editor->isApprovedUrl($page['url'])) {
                    $url = $page['url'];
                    $text = trim($text . "\n\n" . $page['text']);
                    $verified = true;
                }
            }

            if (! $verified && ! $this->editor->isApprovedUrl($url)) {
                continue;
            }

            $sources[] = ['title' => $source['title'], 'url' => $url];
            if ($text !== '') {
                $evidence[] = ['url' => $url, 'title' => $source['title'], 'text' => $text];
            }
        }

        $draft['sources'] = $sources;

        return [$draft, $evidence];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<int, string>  $issues
     * @param  array<string, mixed>|null  $check
     * @return array{status: 'rejected', provider: string|null, title: string, issues: array<int, string>, fact_check?: array<string, mixed>}
     */
    private function reject(array $draft, array $issues, ?array $check = null): array
    {
        $this->rememberRejected(array_column($draft['sources'], 'url'));

        Log::warning('Automated news draft rejected', [
            'title' => $draft['title'],
            'issues' => $issues,
            'sources' => array_column($draft['sources'], 'url'),
        ]);

        return array_filter([
            'status' => 'rejected',
            'provider' => $draft['provider'] ?? null,
            'title' => $draft['title'],
            'issues' => $issues,
            'fact_check' => $check,
        ], static fn ($value): bool => $value !== null);
    }

    /** @return array<int, string> */
    private function recentlyRejectedUrls(): array
    {
        $rejected = Cache::get(self::REJECTED_URLS_CACHE_KEY, []);

        return array_keys(array_filter(
            is_array($rejected) ? $rejected : [],
            static fn ($expiresAt): bool => (int) $expiresAt > now()->getTimestamp(),
        ));
    }

    /** @param array<int, string> $urls */
    private function rememberRejected(array $urls): void
    {
        $hours = (int) config('mawie.automated_news.rejected_story_cooldown_hours', 24);
        $expiresAt = now()->addHours($hours)->getTimestamp();
        $rejected = array_fill_keys($this->recentlyRejectedUrls(), $expiresAt);

        foreach ($urls as $url) {
            $rejected[$url] = $expiresAt;
        }

        Cache::put(self::REJECTED_URLS_CACHE_KEY, $rejected, now()->addHours($hours));
    }

    private function arabicScriptShare(string $text): float
    {
        $letters = preg_match_all('/\p{L}/u', $text);
        $arabic = preg_match_all('/\p{Arabic}/u', $text);

        return $letters > 0 ? $arabic / $letters : 0.0;
    }

    // Overlap of meaningful words between two headlines (0 = unrelated, 1 = identical).
    private function titleSimilarity(string $a, string $b): float
    {
        $words = static function (string $title): array {
            $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($title)) ?: [];
            $stop = ['the', 'a', 'an', 'of', 'in', 'on', 'for', 'to', 'and', 'as', 'at', 'by', 'with', 'from', 'afghan', 'afghanistan', 'women', 'taliban'];

            return array_unique(array_filter($tokens, static fn (string $t): bool => mb_strlen($t) > 2 && ! in_array($t, $stop, true)));
        };

        $first = $words($a);
        $second = $words($b);
        $union = count(array_unique([...$first, ...$second]));

        return $union === 0 ? 0.0 : count(array_intersect($first, $second)) / $union;
    }

    // A banner that cannot be drawn never stops the story: it goes out with the plain photo instead.
    private function drawBanners(News $news): void
    {
        try {
            (new NewsBanner($news))->save();
        } catch (Throwable $exception) {
            Log::warning('Could not draw the automated news banner', ['news_id' => $news->id, 'error' => $exception->getMessage()]);
        }
    }

    private function share(News $news, bool $shareToFacebook, bool $syncFacebook): string
    {
        if (! $shareToFacebook) {
            return 'skipped';
        }

        if (! FacebookPage::isConfigured()) {
            return 'not_configured';
        }

        if (! $syncFacebook) {
            ShareToFacebook::dispatch($news);

            return 'queued';
        }

        $job = new ShareToFacebook($news);

        try {
            $job->handle(app(FacebookPage::class));

            return 'shared';
        } catch (Throwable $exception) {
            $job->failed($exception);

            return 'failed';
        }
    }
}
