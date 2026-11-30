<?php

namespace App\Services;

use App\Jobs\ShareToFacebook;
use App\Models\News;
use Throwable;

// Coordinates drafting the daily top story via Gemini, saving it as a published
// website News item, and sharing it to the organization's Facebook Page.
class AutomatedNewsPublisher
{
    public function __construct(
        private readonly GeminiNewsEditor $editor,
        private readonly SourceImageDownloader $images,
    ) {
    }

    /**
     * Research, draft, publish on the website, and optionally share to Facebook.
     *
     * @return array{status: 'published'|'skipped_today'|'not_found', news: News|null, facebook: 'shared'|'queued'|'skipped'|'not_configured'|'failed'}
     */
    public function publish(bool $shareToFacebook = true, bool $syncFacebook = false, bool $force = false): array
    {
        if (! $force && $this->publishedToday()) {
            return [
                'status' => 'skipped_today',
                'news' => null,
                'facebook' => 'skipped',
            ];
        }

        $recentTitles = News::query()
            ->where('published_at', '>=', now()->subDays(7)->toDateString())
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(10)
            ->pluck('title')
            ->all();

        $draft = $this->editor->draftTopStory($recentTitles);

        if ($draft === null) {
            return [
                'status' => 'not_found',
                'news' => null,
                'facebook' => 'skipped',
            ];
        }

        $imagePath = $this->images->downloadFromSources(
            $draft['sources'],
            $draft['image_candidates'] ?? [],
        );

        $news = News::create([
            'title' => $draft['title'],
            'title_fa' => $draft['title_fa'],
            'body' => $draft['body'],
            'body_fa' => $draft['body_fa'],
            'sources' => $draft['sources'],
            'hashtags' => $draft['hashtags'],
            'image' => $imagePath,
            'is_automated' => true,
            'published_at' => today(),
        ]);

        $facebookStatus = $this->share($news, $shareToFacebook, $syncFacebook);

        return [
            'status' => 'published',
            'provider' => $draft['provider'] ?? null,
            'news' => $news->fresh(),
            'facebook' => $facebookStatus,
        ];
    }

    public function publishedToday(): bool
    {
        return News::query()
            ->where('is_automated', true)
            ->whereDate('published_at', today())
            ->exists();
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
