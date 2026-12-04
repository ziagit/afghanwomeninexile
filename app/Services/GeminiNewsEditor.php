<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

// Researches verified news from the past 24 hours across the 11 approved sources
// using Gemini API (with automatic fallback to the free AiGateway + official RSS feeds),
// drafts a bilingual (English + Dari) article for afghanwomeninexile.org, and runs a
// separate strict fact-check of that draft against the source articles.
class GeminiNewsEditor
{
    public function __construct(
        private readonly VerifiedNewsFeed $feeds,
        private readonly AiGateway $gateway,
        private readonly SourceArticleReader $reader,
    ) {
    }

    public static function isConfigured(): bool
    {
        return self::hasGeminiKey() || AiGateway::isConfigured();
    }

    public static function hasGeminiKey(): bool
    {
        return filled(config('services.gemini.key'));
    }

    /**
     * Research credible sources and draft the top story from the past 24 hours.
     * Returns null when no verified story from the past 24 hours can be confirmed.
     *
     * @param  array<int, string>  $recentTitles  Recently published titles to avoid repeating.
     * @param  array<int, string>  $excludedUrls  Source URLs already covered or recently rejected.
     * @return array{
     *     provider: string,
     *     title: string,
     *     title_fa: string|null,
     *     summary: string|null,
     *     summary_fa: string|null,
     *     body: string,
     *     body_fa: string|null,
     *     hashtags: string,
     *     sources: array<int, array{title: string, url: string}>,
     *     image_candidates: array<int, string>,
     *     feed_evidence: array<string, string>
     * }|null
     */
    public function draftTopStory(array $recentTitles = [], array $excludedUrls = []): ?array
    {
        if (! self::isConfigured()) {
            throw new RuntimeException('AI news editor is not configured: set GOOGLE_GEMINI_API_KEY or AI_GATEWAY_KEY in .env.');
        }

        $excluded = array_fill_keys(array_map(static fn (string $url): string => self::urlKey($url), $excludedUrls), true);
        $feedArticles = array_values(array_filter(
            $this->feeds->collectPast24Hours(),
            static fn (array $article): bool => ! isset($excluded[self::urlKey($article['url'])]),
        ));
        $feedArticles = $this->withArticleText($feedArticles);

        $systemPrompt = $this->systemPrompt($feedArticles !== []);
        $userPrompt = $this->userPrompt($recentTitles, $feedArticles, $excludedUrls);

        $generated = $this->generate($systemPrompt, $userPrompt, useSearch: $feedArticles === [], temperature: 0.6, allowGateway: $feedArticles !== []);
        if ($generated === null) {
            return null;
        }

        [$rawText, $geminiPayload, $provider] = $generated;
        $decoded = $this->decodeJson($rawText);

        if (($decoded['found'] ?? true) === false) {
            return null;
        }

        $title = $this->cleanInline((string) ($decoded['title'] ?? ''));
        $body = $this->cleanBody((string) ($decoded['body'] ?? ''));

        if ($title === '' || $body === '') {
            throw new RuntimeException('AI news editor response was missing a valid headline or article body.');
        }

        $titleFa = $this->cleanInline((string) ($decoded['title_fa'] ?? ''));
        $bodyFa = $this->cleanBody((string) ($decoded['body_fa'] ?? ''));
        $sources = $feedArticles !== []
            ? $this->citedFeedSources($decoded, $feedArticles)
            : $this->mergeSources($decoded['sources'] ?? [], $geminiPayload);

        if ($sources === []) {
            return null;
        }

        $hashtags = $this->normalizeHashtags($decoded['hashtags'] ?? []);
        $imageCandidates = $this->matchingFeedImages($sources, $feedArticles);
        $summary = $this->cleanInline((string) ($decoded['summary'] ?? ''));
        $summaryFa = $this->cleanInline((string) ($decoded['summary_fa'] ?? ''));

        return [
            'provider' => $provider,
            'title' => Str::limit($title, 255, ''),
            'title_fa' => $titleFa !== '' ? Str::limit($titleFa, 255, '') : null,
            'summary' => $summary !== '' ? Str::limit($summary, 300, '') : null,
            'summary_fa' => $summaryFa !== '' ? Str::limit($summaryFa, 300, '') : null,
            'body' => $body,
            'body_fa' => $bodyFa !== '' ? $bodyFa : null,
            'hashtags' => $hashtags,
            'sources' => $sources,
            'image_candidates' => $imageCandidates,
            'feed_evidence' => $this->matchingFeedEvidence($sources, $feedArticles),
        ];
    }

    /**
     * Independent second pass that checks every claim in the draft against the source material.
     * Fails closed: any unsupported claim, unreadable verdict, or AI error means the story is rejected.
     *
     * @param  array{title: string, title_fa: string|null, summary: string|null, body: string, body_fa: string|null}  $draft
     * @param  array<int, array{url: string, title: string, text: string}>  $evidence
     * @return array{approved: bool, confidence: int, issues: array<int, string>, provider: string}
     */
    public function factCheck(array $draft, array $evidence): array
    {
        $rejected = static fn (string $issue, string $provider = 'none'): array => [
            'approved' => false,
            'confidence' => 0,
            'issues' => [$issue],
            'provider' => $provider,
        ];

        if ($evidence === []) {
            return $rejected('No readable source material was available to verify the story against.');
        }

        $sourceBlocks = [];
        foreach ($evidence as $index => $item) {
            $sourceBlocks[] = '[Source ' . ($index + 1) . '] ' . $item['title'] . "\nURL: " . $item['url'] . "\n" . $item['text'];
        }

        $userPrompt = implode("\n\n", [
            'Current date: ' . now('UTC')->format('Y-m-d') . '.',
            "SOURCE MATERIAL:\n\n" . implode("\n\n---\n\n", $sourceBlocks),
            "DRAFT TO CHECK:\n\nEnglish headline: {$draft['title']}\nEnglish summary: " . ($draft['summary'] ?? '') . "\n\nEnglish body:\n{$draft['body']}\n\nDari headline: " . ($draft['title_fa'] ?? '') . "\n\nDari body:\n" . ($draft['body_fa'] ?? ''),
        ]);

        try {
            $generated = $this->generate($this->factCheckPrompt(), $userPrompt, useSearch: false, temperature: 0.0, allowGateway: true);
        } catch (Throwable $exception) {
            return $rejected('Fact-check could not run: ' . Str::limit($exception->getMessage(), 200));
        }

        if ($generated === null) {
            return $rejected('Fact-check returned no answer.');
        }

        [$rawText, , $provider] = $generated;

        try {
            $verdict = $this->decodeJson($rawText);
        } catch (Throwable) {
            return $rejected('Fact-check answer was not valid JSON.', $provider);
        }

        $issues = array_values(array_filter(array_map(
            fn ($issue): string => $this->cleanInline(is_scalar($issue) ? (string) $issue : (string) json_encode($issue, JSON_UNESCAPED_UNICODE)),
            is_array($verdict['issues'] ?? null) ? $verdict['issues'] : [],
        )));
        $confidence = max(0, min(100, (int) ($verdict['confidence'] ?? 0)));

        return [
            'approved' => ($verdict['approved'] ?? false) === true && $issues === [],
            'confidence' => $confidence,
            'issues' => $issues,
            'provider' => $provider,
        ];
    }

    /**
     * Ask the editor to fix the problems the fact-check found, using only the source material.
     * Returns the corrected draft (sources and hashtags unchanged), or null if no usable fix came back.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<int, string>  $issues
     * @param  array<int, array{url: string, title: string, text: string}>  $evidence
     * @return array<string, mixed>|null
     */
    public function revise(array $draft, array $issues, array $evidence): ?array
    {
        $sourceBlocks = [];
        foreach ($evidence as $index => $item) {
            $sourceBlocks[] = '[Source ' . ($index + 1) . '] ' . $item['title'] . "\n" . $item['text'];
        }

        $systemPrompt = implode("\n", [
            'You are the senior editor at afghanwomeninexile.org. A fact-checker found problems in a draft news article. Fix every problem using ONLY the source material provided.',
            '- Remove or correct each flagged statement. If a statement cannot be supported by the sources, delete it rather than rewording it.',
            '- Do not add any new facts, names, numbers, dates, or quotes.',
            '- Make the Dari text say exactly what the English says, in natural Afghan Dari.',
            '- Keep the natural, human reporting voice and the same structure. Keep the headline 50-70 characters and the summaries 140-160 characters.',
            'Return ONLY a JSON object with the keys "title", "title_fa", "summary", "summary_fa", "body", "body_fa".',
        ]);

        $userPrompt = implode("\n\n", [
            "PROBLEMS FOUND:\n- " . implode("\n- ", $issues),
            "SOURCE MATERIAL:\n\n" . implode("\n\n---\n\n", $sourceBlocks),
            'DRAFT:' . "\n" . json_encode(array_intersect_key($draft, array_flip(['title', 'title_fa', 'summary', 'summary_fa', 'body', 'body_fa'])), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        ]);

        try {
            $generated = $this->generate($systemPrompt, $userPrompt, useSearch: false, temperature: 0.2, allowGateway: true);
            $decoded = $generated !== null ? $this->decodeJson($generated[0]) : null;
        } catch (Throwable $exception) {
            Log::info('Automated news revision failed', ['error' => $exception->getMessage()]);

            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $revised = [
            'title' => Str::limit($this->cleanInline((string) ($decoded['title'] ?? '')), 255, ''),
            'title_fa' => Str::limit($this->cleanInline((string) ($decoded['title_fa'] ?? '')), 255, ''),
            'summary' => Str::limit($this->cleanInline((string) ($decoded['summary'] ?? '')), 300, ''),
            'summary_fa' => Str::limit($this->cleanInline((string) ($decoded['summary_fa'] ?? '')), 300, ''),
            'body' => $this->cleanBody((string) ($decoded['body'] ?? '')),
            'body_fa' => $this->cleanBody((string) ($decoded['body_fa'] ?? '')),
        ];

        if ($revised['title'] === '' || $revised['body'] === '') {
            return null;
        }

        return [...$draft, ...array_map(static fn (string $value): ?string => $value !== '' ? $value : null, $revised)];
    }

    public function isApprovedUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host !== '' && $this->hostMatchesApprovedDomain($host);
    }

    /**
     * Call Gemini (trying each fallback model) and then the AiGateway if allowed.
     * Returns null when nothing could answer and there is no error worth surfacing.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: string}|null
     */
    private function generate(string $systemPrompt, string $userPrompt, bool $useSearch, float $temperature, bool $allowGateway): ?array
    {
        $geminiError = null;

        if (self::hasGeminiKey()) {
            foreach ($this->geminiModelsToTry() as $model) {
                try {
                    [$rawText, $payload] = $this->callGemini($model, $systemPrompt, $userPrompt, $useSearch, $temperature);

                    return [$rawText, $payload, 'Gemini (' . $model . ')'];
                } catch (Throwable $exception) {
                    $geminiError = $exception;

                    Log::info('Gemini model unavailable; trying next fallback', [
                        'model' => $model,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }

            if (! AiGateway::isConfigured()) {
                throw $geminiError;
            }
        }

        // The gateway has no web search, so it can only work from material we hand it.
        if (! $allowGateway) {
            if ($geminiError !== null) {
                throw $geminiError;
            }

            return null;
        }

        $provider = $geminiError !== null
            ? 'AiGateway (fallback — Gemini failed: ' . Str::limit($geminiError->getMessage(), 120) . ')'
            : 'AiGateway';

        $rawText = $this->gateway->chat([
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ]);

        return [$rawText, [], $provider];
    }

    /** @return array<int, string> */
    private function geminiModelsToTry(): array
    {
        $primary = trim((string) config('services.gemini.model', 'gemini-3.5-flash'));
        $fallbacks = config('services.gemini.fallback_models', ['gemini-3.5-flash', 'gemini-3.5-flash-lite']);

        $models = array_filter(array_map(
            static fn ($m): string => trim((string) $m),
            [$primary, ...(is_array($fallbacks) ? $fallbacks : [])],
        ));

        return array_values(array_unique($models));
    }

    /** @return array{0: string, 1: array<string, mixed>} */
    private function callGemini(string $model, string $systemPrompt, string $userPrompt, bool $useSearch, float $temperature): array
    {
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $endpoint = $baseUrl . '/models/' . rawurlencode($model) . ':generateContent';

        $body = [
            'system_instruction' => [
                'parts' => [
                    ['text' => $systemPrompt],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $userPrompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => $temperature,
            ],
        ];

        if ($useSearch) {
            $body['tools'] = [
                ['google_search' => new stdClass()],
            ];
        }

        $response = Http::withHeaders([
            'x-goog-api-key' => (string) config('services.gemini.key'),
        ])
            ->acceptJson()
            ->timeout(90)
            ->post($endpoint, $body);

        if ($response->failed()) {
            $message = $response->json('error.message') ?? ('Gemini API returned HTTP ' . $response->status() . '.');
            throw new RuntimeException((string) $message);
        }

        $payload = $response->json();
        $payload = is_array($payload) ? $payload : [];
        $rawText = $this->extractText($payload);

        if ($rawText === '') {
            throw new RuntimeException('Gemini API returned an empty response.');
        }

        return [$rawText, $payload];
    }

    private function systemPrompt(bool $hasVerifiedFeedItems): string
    {
        $sourceInstruction = $hasVerifiedFeedItems
            ? 'You are provided with verified articles published in the past 24 hours pulled directly from our exclusive list of approved sources. Base your article strictly on the verified feed items provided below — select the single most significant story about the rights, safety, and situation of Afghan women globally, and cite the articles you used ONLY by their [number] in `source_ids`. Never write article URLs yourself.'
            : 'Use Google Search to research ONLY the following exclusive list of verified sources for the most significant, verified news from the past 24 hours regarding the rights, safety, and situation of Afghan women globally (inside Afghanistan and in exile):';

        return implode("\n", [
            'You are the automated news editor for afghanwomeninexile.org — the Movement of Afghan Women in Exile (MAWIE), whose official Dari name is «جنبش زنان افغان در تبعید».',
            $sourceInstruction,
            ...$this->formattedApprovedSources(),
            '',
            'ACCURACY RULES (these come before everything else):',
            '- Cite and use EXCLUSIVELY the approved sources and domains listed above. Never use or link any other outlet, blog, or social post.',
            '- Every fact (names, job titles, numbers, dates, places, quotes, who said or did what) must come from the approved source material. Do not fill gaps from memory, do not guess, and do not round or "improve" numbers.',
            '- Attribute claims to the outlet or person that made them by name ("according to Amu TV", "UNAMA said"), never with [numbers] in the text. Report allegations as allegations.',
            '- Quote only words that appear in the source, exactly. If you are unsure of the exact wording, paraphrase without quotation marks.',
            '- The only background you may add without a source is widely documented context such as the Taliban taking power in August 2021 and their bans on girls\' secondary and university education. No background statistics.',
            '- Pick a story that is genuinely news from the past 24 hours and clearly about Afghan women or girls. Skip opinion pieces, old stories resurfacing, and stories where Afghan women are only mentioned in passing.',
            '- If you are not sure a story meets every rule, return {"found": false}. Publishing nothing is always better than publishing something wrong.',
            '',
            'VOICE (write like a person, not a machine):',
            '- Write like an experienced reporter at a small, independent newsroom run by Afghan women: warm, direct, and precise. Not a press release and not a school essay.',
            '- Open with the news itself in the first sentence: who did what, where, and when. No scene-setting or throat-clearing.',
            '- Mix short and longer sentences. Use plain, concrete words. Prefer active voice and specific details over adjectives.',
            '- Never use these overused phrases or anything like them: "in a world where", "delve", "tapestry", "testament to", "navigate the complexities", "landscape", "underscores", "sheds light", "it is worth noting", "plays a crucial role", "in today\'s", "multifaceted", "a stark reminder", "amid growing concerns", "in conclusion", "the road ahead", "only time will tell".',
            '- Do not end with a moral, a rhetorical question, or a summary of what you already said. End on the most useful concrete fact or on what happens next, if the sources say.',
            '- Headings are optional. If the story is long enough to need them, use one or two short headings specific to this story (never generic ones like "Summary of the Event", "Background", "Impact" or "Conclusion"), written as `## Heading` on their own line with blank lines around them.',
            '- Close with one short paragraph on what this means for Afghan women, written from the perspective of the Movement of Afghan Women in Exile. It may explain why the news matters but must not add any new facts, numbers, or quotes.',
            '- Length: 250 to 550 words in English, depending on how much the sources actually report. Never pad a thin story. No markdown bold, italics, bullet lists, raw URLs, a "Sources:" section, or hashtags inside the body.',
            '',
            'DARI:',
            '- `title_fa`, `summary_fa` and `body_fa` are required, because Facebook posts are published only in Dari.',
            '- Write natural Afghan Dari as spoken and read in Kabul and Herat, not Iranian Farsi (for example مکتب not مدرسه, پوهنتون where appropriate, شاروالی not شهرداری). It must say exactly what the English says, with nothing added or left out, and read like it was written in Dari, not translated word for word.',
            '- Always refer to MAWIE as «جنبش زنان افغان در تبعید».',
            '',
            'SEARCH AND SOCIAL:',
            '- `title`: a clear, specific news headline of 50 to 70 characters that names the place or actor and the key fact, using the words people would search for (for example "Afghan women", "Taliban", "girls\' education"). No clickbait, no colons-for-drama, no exaggeration beyond what the sources say.',
            '- `summary` / `summary_fa`: one or two plain sentences, 140 to 160 characters, that state the news for search results and link previews.',
            '- `hashtags`: 4 to 6 relevant Dari hashtags using underscores for multi-word tags (for example `#زنان_افغان`, `#افغانستان`, `#حقوق_زنان`, `#جنبش_زنان_افغان_در_تبعید`), plus a topic-specific one when it fits.',
            '',
            'Return ONLY a single valid JSON object (no commentary before or after it) with these exact keys:',
            '{',
            '  "found": true,',
            '  "title": "English headline, 50-70 characters",',
            '  "title_fa": "Dari headline",',
            '  "summary": "English summary, 140-160 characters",',
            '  "summary_fa": "Dari summary",',
            '  "body": "English article with blank lines between paragraphs",',
            '  "body_fa": "Dari article with blank lines between paragraphs",',
            $hasVerifiedFeedItems
                ? '  "source_ids": [1, 4],'
                : '  "sources": [{"title": "Approved Source Name — Article Title", "url": "https://..."}],',
            '  "hashtags": ["#زنان_افغان", "#افغانستان", "#حقوق_زنان", "#جنبش_زنان_افغان_در_تبعید"]',
            '}',
            'If no approved source published a story that meets every accuracy rule within the past 24 hours, return {"found": false}.',
        ]);
    }

    private function factCheckPrompt(): string
    {
        return implode("\n", [
            'You are the strict fact-checker for afghanwomeninexile.org. A news article was drafted by another writer. Nothing is published unless you approve it, and a wrong story would seriously harm the organization\'s credibility, so when in doubt, reject.',
            'Check the draft ONLY against the SOURCE MATERIAL provided. Do not use your own knowledge to confirm facts, except widely documented context such as the Taliban taking power in August 2021 and their bans on girls\' secondary and university education.',
            'Reject the draft if ANY of these is true:',
            '- A name, job title, organization, number, date, place, or event in the draft is not stated in, or directly implied by, the source material.',
            '- A quotation is not found word for word in the source material.',
            '- A claim is attributed to the wrong person or outlet, or an allegation is presented as established fact.',
            '- The headline or summary exaggerates or goes beyond what the sources report.',
            '- The closing perspective paragraph introduces new facts, numbers, or quotes.',
            '- The Dari text adds, removes, or changes any fact compared with the English text.',
            '- The story is not clearly about Afghan women or girls, or the source material shows it is old news rather than a recent development.',
            '- Any listed source is about a different event than the draft (check each source\'s own headline and text). The draft must be supported by the sources it cites, not by unrelated material.',
            '- The source material is too thin to confirm the main claim of the story.',
            'Return ONLY a single JSON object: {"approved": true or false, "confidence": 0-100, "issues": ["each problem, quoting the exact words from the draft"]}.',
            '`approved` may be true only when `issues` is empty. `confidence` is how sure you are that every statement in the draft is supported by the sources.',
        ]);
    }

    /**
     * @param  array<int, string>  $recentTitles
     * @param  array<int, array{source: string, title: string, url: string, summary: string, published_at: string, score: int}>  $feedArticles
     */
    private function userPrompt(array $recentTitles, array $feedArticles = [], array $excludedUrls = []): string
    {
        $now = now('UTC')->format('Y-m-d H:i \U\T\C');
        $domains = implode(', ', $this->approvedDomains());
        $lines = [
            "Current date and time: {$now}.",
        ];

        if ($feedArticles !== []) {
            $lines[] = 'Below are verified articles published in the past 24 hours from our approved sources. Choose the single most significant story about Afghan women\'s rights, safety, education, humanitarian conditions, or exile, and draft the complete bilingual blog post in the required JSON format using ONLY facts from these verified articles, citing them by [number] in `source_ids`:';
            $lines[] = '';
            foreach ($feedArticles as $index => $article) {
                $num = $index + 1;
                $lines[] = "[{$num}] Source: {$article['source']} | Published: {$article['published_at']}";
                $lines[] = "Title: {$article['title']}";
                $lines[] = "URL: {$article['url']}";
                if ($article['summary'] !== '') {
                    $lines[] = "Summary: {$article['summary']}";
                }
                if (($article['text'] ?? '') !== '') {
                    $lines[] = 'Article text: ' . Str::limit($article['text'], 3000);
                }
                $lines[] = '';
            }
        } else {
            $lines[] = "Search exclusively across these approved source domains ({$domains}) for the most significant, verified news published in the past 24 hours regarding the rights, safety, education, humanitarian conditions, asylum/exile status, or advocacy of Afghan women globally.";
            $lines[] = 'Select the single most important verified story from the approved sources and draft the complete bilingual blog post in the required JSON format, including direct URLs from the approved sources.';
        }

        $recentTitles = array_values(array_filter(array_map('trim', $recentTitles)));
        if ($recentTitles !== []) {
            $lines[] = 'These stories are already on our website. Do NOT cover the same event again, even from a different outlet or angle:';
            foreach (array_slice($recentTitles, 0, 30) as $title) {
                $lines[] = '- ' . $title;
            }
        }

        $excludedUrls = array_values(array_filter(array_map('trim', $excludedUrls)));
        if ($feedArticles === [] && $excludedUrls !== []) {
            $lines[] = 'Do not use these articles; they were already covered or failed our checks:';
            foreach (array_slice($excludedUrls, 0, 30) as $url) {
                $lines[] = '- ' . $url;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Attach the readable article text to the highest-ranked feed items so the story is
     * written from the full report rather than a one-line RSS summary.
     *
     * @param  array<int, array<string, mixed>>  $feedArticles
     * @return array<int, array<string, mixed>>
     */
    private function withArticleText(array $feedArticles, int $limit = 6): array
    {
        foreach (array_slice(array_keys($feedArticles), 0, $limit) as $index) {
            $page = $this->reader->read((string) $feedArticles[$index]['url']);
            $feedArticles[$index]['text'] = $page['text'] ?? '';
        }

        return $feedArticles;
    }

    /**
     * Sources for a story written from the verified feed: only articles the model cited by number
     * (or by an exact feed URL), so a mistyped or invented link can never be published.
     *
     * @param  array<string, mixed>  $decoded
     * @param  array<int, array<string, mixed>>  $feedArticles
     * @return array<int, array{title: string, url: string}>
     */
    private function citedFeedSources(array $decoded, array $feedArticles): array
    {
        $cited = [];

        foreach ((array) ($decoded['source_ids'] ?? []) as $id) {
            if (is_numeric($id) && isset($feedArticles[(int) $id - 1])) {
                $cited[(int) $id - 1] = true;
            }
        }

        $indexByUrl = [];
        foreach ($feedArticles as $index => $article) {
            $indexByUrl[self::urlKey((string) $article['url'])] = $index;
        }

        foreach ((array) ($decoded['sources'] ?? []) as $source) {
            $key = self::urlKey(is_array($source) ? (string) ($source['url'] ?? '') : '');
            if (isset($indexByUrl[$key])) {
                $cited[$indexByUrl[$key]] = true;
            }
        }

        $sources = [];
        foreach (array_keys($cited) as $index) {
            $article = $feedArticles[$index];
            $sources[] = [
                'title' => Str::limit(trim(($article['source'] !== '' ? $article['source'] . ' — ' : '') . $article['title']), 200),
                'url' => (string) $article['url'],
            ];
        }

        return array_slice($sources, 0, 8);
    }

    private static function urlKey(string $url): string
    {
        return strtolower(rtrim(trim($url), '/'));
    }

    /**
     * Feed titles and summaries for the cited articles, keyed by URL, as fact-check evidence.
     *
     * @param  array<int, array{title: string, url: string}>  $sources
     * @param  array<int, array<string, mixed>>  $feedArticles
     * @return array<string, string>
     */
    private function matchingFeedEvidence(array $sources, array $feedArticles): array
    {
        $byUrl = [];
        foreach ($feedArticles as $article) {
            $byUrl[self::urlKey((string) $article['url'])] = trim(implode("\n\n", array_filter([
                ($article['source'] ?? '') . ' — ' . ($article['title'] ?? '') . ' (published ' . ($article['published_at'] ?? '') . ')',
                $article['summary'] ?? '',
                $article['text'] ?? '',
            ])));
        }

        $evidence = [];
        foreach ($sources as $source) {
            if (isset($byUrl[self::urlKey($source['url'])])) {
                $evidence[$source['url']] = $byUrl[self::urlKey($source['url'])];
            }
        }

        return $evidence;
    }

    /** @param array<string, mixed> $payload */
    private function extractText(array $payload): string
    {
        $parts = $payload['candidates'][0]['content']['parts'] ?? [];
        if (! is_array($parts)) {
            return '';
        }

        $chunks = [];
        foreach ($parts as $part) {
            if (! is_array($part) || ! empty($part['thought'])) {
                continue;
            }

            if (isset($part['text']) && is_string($part['text'])) {
                $chunks[] = $part['text'];
            }
        }

        return trim(implode("\n", $chunks));
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $rawText): array
    {
        $candidate = trim($rawText);

        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $candidate, $matches)) {
            $candidate = $matches[1];
        } elseif (($start = strpos($candidate, '{')) !== false && ($end = strrpos($candidate, '}')) !== false && $end > $start) {
            $candidate = substr($candidate, $start, $end - $start + 1);
        }

        $decoded = json_decode($candidate, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Gemini API did not return valid JSON.');
        }

        return $decoded;
    }

    private function cleanInline(string $text): string
    {
        $text = str_replace(['**', '__'], '', $text);
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? '';

        return trim($text);
    }

    private function cleanBody(string $body): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", trim($body));
        $body = str_replace(['**', '__'], '', $body);
        // Drop citation markers like [1] or [2, 5]; sources are listed separately.
        $body = preg_replace('/\s*\[\d+(?:\s*,\s*\d+)*\]/u', '', $body) ?? $body;
        // Strip a trailing raw Sources/URLs block if the model appended one despite instructions.
        $body = preg_replace('/\n+(?:#{1,4}\s*)?(?:Credible\s+)?Sources\s*:?\s*\n(?:\s*[-*•]\s*.*\n?)+$/iu', '', $body) ?? $body;
        // Ensure blank lines around markdown section headings so News::contentBlocks() always parses them cleanly.
        $body = preg_replace('/([^\n])\n(#{1,4}\s+)/u', "$1\n\n$2", $body) ?? $body;
        $body = preg_replace('/(^#{1,4}\s+[^\n]+)\n([^\n#])/mu', "$1\n\n$2", $body) ?? $body;
        $body = preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;

        return trim($body);
    }

    /**
     * Combine sources cited in the JSON with Google Search grounding chunks,
     * keeping ONLY entries that belong to the approved source allowlist.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, array{title: string, url: string}>
     */
    private function mergeSources(mixed $jsonSources, array $payload): array
    {
        $merged = [];
        $seen = [];

        $add = function (string $title, string $url, bool $allowGroundingRedirect = false) use (&$merged, &$seen): void {
            $url = trim($url);
            $title = trim($title);

            if ($url === '' || ! preg_match('#^https?://#i', $url)) {
                return;
            }

            $key = strtolower(rtrim($url, '/'));

            if (! $this->isApprovedSource($url, $title, $allowGroundingRedirect)) {
                return;
            }

            if (isset($seen[$key])) {
                return;
            }

            $seen[$key] = true;
            $merged[] = [
                'title' => $title !== '' ? Str::limit($title, 200) : (parse_url($url, PHP_URL_HOST) ?: $url),
                'url' => $url,
            ];
        };

        if (is_array($jsonSources)) {
            foreach ($jsonSources as $source) {
                if (is_array($source)) {
                    $add((string) ($source['title'] ?? ''), (string) ($source['url'] ?? ''), false);
                }
            }
        }

        $chunks = $payload['candidates'][0]['groundingMetadata']['groundingChunks'] ?? [];
        if (is_array($chunks)) {
            foreach ($chunks as $chunk) {
                $web = is_array($chunk) ? ($chunk['web'] ?? null) : null;
                if (is_array($web)) {
                    $add((string) ($web['title'] ?? ''), (string) ($web['uri'] ?? ''), true);
                }
            }
        }

        return array_slice($merged, 0, 8);
    }

    /** @return array<int, string> */
    private function formattedApprovedSources(): array
    {
        $lines = [];

        foreach ($this->approvedSourceGroups() as $group => $sources) {
            $items = [];
            foreach ($sources as $source) {
                $domains = implode(', ', $source['domains']);
                $items[] = "{$source['name']} ({$domains})";
            }

            if ($items !== []) {
                $lines[] = "- {$group}: " . implode('; ', $items) . '.';
            }
        }

        return $lines;
    }

    /** @return array<string, array<int, array{name: string, domains: array<int, string>}>> */
    private function approvedSourceGroups(): array
    {
        $groups = config('mawie.automated_news_sources', []);

        return is_array($groups) ? $groups : [];
    }

    /** @return array<int, string> */
    private function approvedDomains(): array
    {
        $domains = [];

        foreach ($this->approvedSourceGroups() as $sources) {
            foreach ($sources as $source) {
                foreach ($source['domains'] ?? [] as $domain) {
                    $domain = strtolower(trim((string) $domain));
                    if ($domain !== '' && ! in_array($domain, $domains, true)) {
                        $domains[] = $domain;
                    }
                }
            }
        }

        return $domains;
    }

    private function isApprovedSource(string $url, string $title, bool $allowGroundingRedirect): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }

        if ($this->hostMatchesApprovedDomain($host)) {
            return true;
        }

        // Gemini Search grounding sometimes returns vertexaisearch redirect URLs whose title is the source domain/name.
        if ($allowGroundingRedirect && $host === 'vertexaisearch.cloud.google.com') {
            return $this->titleMatchesApprovedSource($title);
        }

        return false;
    }

    private function hostMatchesApprovedDomain(string $host): bool
    {
        $host = strtolower(trim($host, '.'));

        foreach ($this->approvedDomains() as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    private function titleMatchesApprovedSource(string $title): bool
    {
        $normalized = strtolower(trim($title));
        if ($normalized === '') {
            return false;
        }

        if ($this->hostMatchesApprovedDomain($normalized)) {
            return true;
        }

        foreach ($this->approvedDomains() as $domain) {
            if (preg_match('/(^|[^a-z0-9.-])' . preg_quote($domain, '/') . '([^a-z0-9.-]|$)/i', $normalized)) {
                return true;
            }
        }

        foreach ($this->approvedSourceGroups() as $sources) {
            foreach ($sources as $source) {
                $name = strtolower(trim((string) ($source['name'] ?? '')));
                if ($name !== '' && preg_match('/\b' . preg_quote($name, '/') . '\b/i', $normalized)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function normalizeHashtags(mixed $raw): string
    {
        $items = is_array($raw)
            ? $raw
            : (preg_split('/[\s,]+/u', trim((string) $raw)) ?: []);

        $tags = [];
        foreach ($items as $item) {
            $clean = preg_replace('/[^\p{L}\p{N}_]/u', '', ltrim(trim((string) $item), '#')) ?? '';
            if ($clean === '') {
                continue;
            }

            $tag = '#' . $clean;
            if (! in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }

        if ($tags === []) {
            $tags = ['#زنان_افغان', '#افغانستان', '#حقوق_بشر', '#حقوق_زنان', '#جنبش_زنان_افغان_در_تبعید'];
        }

        return implode(' ', array_slice($tags, 0, 8));
    }

    /**
     * Collect RSS image URLs for the feed articles cited in the drafted story.
     *
     * @param  array<int, array{title: string, url: string}>  $sources
     * @param  array<int, array<string, mixed>>  $feedArticles
     * @return array<int, string>
     */
    private function matchingFeedImages(array $sources, array $feedArticles): array
    {
        $byUrl = [];
        foreach ($feedArticles as $article) {
            $img = trim((string) ($article['image_url'] ?? ''));
            if ($img !== '') {
                $byUrl[strtolower(rtrim((string) ($article['url'] ?? ''), '/'))] = $img;
            }
        }

        $images = [];
        foreach ($sources as $source) {
            $key = strtolower(rtrim($source['url'], '/'));
            if (isset($byUrl[$key]) && ! in_array($byUrl[$key], $images, true)) {
                $images[] = $byUrl[$key];
            }
        }

        return $images;
    }
}
