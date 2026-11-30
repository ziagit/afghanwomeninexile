<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

// Researches verified news from the past 24 hours with Gemini + Google Search grounding
// and drafts a bilingual (English + Dari) article for afghanwomeninexile.org.
class GeminiNewsEditor
{
    public static function isConfigured(): bool
    {
        return filled(config('services.gemini.key'));
    }

    /**
     * Research credible sources and draft the top story from the past 24 hours.
     * Returns null when no verified story from the past 24 hours can be confirmed.
     *
     * @param  array<int, string>  $recentTitles  Recently published titles to avoid repeating.
     * @return array{
     *     title: string,
     *     title_fa: string|null,
     *     body: string,
     *     body_fa: string|null,
     *     hashtags: string,
     *     sources: array<int, array{title: string, url: string}>
     * }|null
     */
    public function draftTopStory(array $recentTitles = []): ?array
    {
        if (! self::isConfigured()) {
            throw new RuntimeException('Gemini API is not configured: set GOOGLE_GEMINI_API_KEY in .env.');
        }

        $model = (string) config('services.gemini.model', 'gemini-2.5-flash');
        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $endpoint = $baseUrl . '/models/' . rawurlencode($model) . ':generateContent';

        $response = Http::withHeaders([
            'x-goog-api-key' => (string) config('services.gemini.key'),
        ])
            ->acceptJson()
            ->timeout(120)
            ->post($endpoint, [
                'system_instruction' => [
                    'parts' => [
                        ['text' => $this->systemPrompt()],
                    ],
                ],
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [
                            ['text' => $this->userPrompt($recentTitles)],
                        ],
                    ],
                ],
                'tools' => [
                    ['google_search' => new stdClass()],
                ],
                'generationConfig' => [
                    'temperature' => 0.4,
                ],
            ]);

        if ($response->failed()) {
            $message = $response->json('error.message') ?? ('Gemini API returned HTTP ' . $response->status() . '.');
            throw new RuntimeException((string) $message);
        }

        $payload = $response->json();
        $rawText = $this->extractText(is_array($payload) ? $payload : []);

        if ($rawText === '') {
            throw new RuntimeException('Gemini API returned an empty response.');
        }

        $decoded = $this->decodeJson($rawText);

        if (($decoded['found'] ?? true) === false) {
            return null;
        }

        $title = $this->cleanInline((string) ($decoded['title'] ?? ''));
        $body = $this->cleanBody((string) ($decoded['body'] ?? ''));

        if ($title === '' || $body === '') {
            throw new RuntimeException('Gemini API response was missing a valid headline or article body.');
        }

        $titleFa = $this->cleanInline((string) ($decoded['title_fa'] ?? ''));
        $bodyFa = $this->cleanBody((string) ($decoded['body_fa'] ?? ''));
        $sources = $this->mergeSources($decoded['sources'] ?? [], is_array($payload) ? $payload : []);

        if ($sources === []) {
            return null;
        }

        $hashtags = $this->normalizeHashtags($decoded['hashtags'] ?? []);

        return [
            'title' => Str::limit($title, 255, ''),
            'title_fa' => $titleFa !== '' ? Str::limit($titleFa, 255, '') : null,
            'body' => $body,
            'body_fa' => $bodyFa !== '' ? $bodyFa : null,
            'hashtags' => $hashtags,
            'sources' => $sources,
        ];
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            'You are the automated news editor for afghanwomeninexile.org — the Movement of Afghan Women in Exile (MAWIE), whose official Dari name is «جنبش زنان افغان در تبعید».',
            'Use Google Search to research ONLY the following exclusive list of verified sources for the most significant, verified news from the past 24 hours regarding the rights, safety, and situation of Afghan women globally (inside Afghanistan and in exile):',
            ...$this->formattedApprovedSources(),
            'STRICT SOURCE POLICY: You MUST pull and cite EXCLUSIVELY from the approved sources and domains listed above. Do NOT use, reference, or link to any other news outlet, blog, social post, or domain.',
            'Never invent or fabricate events, quotes, statistics, or URLs. Only report facts confirmed by one or more of the approved sources published within the past 24 hours.',
            'Write in a compelling, empathetic, dignified, and journalistic tone suitable for afghanwomeninexile.org.',
            'Structure the article body with clear section headings using `## Heading` on its own line separated by blank lines (for example: `## Summary of the Event`, `## Impact on the Community`, `## International Response and Outlook`), and reference the approved sources by name within the reporting.',
            'Do not use markdown bold (**), italics (*), or bullet symbols inside paragraphs — write clean, readable prose separated by blank lines.',
            'Provide a faithful, natural Dari translation in `title_fa` and `body_fa` using the same `## Heading` structure and always referring to MAWIE as «جنبش زنان افغان در تبعید» when mentioned.',
            'Return ONLY a single valid JSON object (no commentary before or after it) with these exact keys:',
            '{',
            '  "found": true,',
            '  "title": "Compelling headline in English (max 160 characters)",',
            '  "title_fa": "Natural Dari headline",',
            '  "body": "Full English blog post with ## Headings and blank lines between paragraphs",',
            '  "body_fa": "Full Dari translation with ## Headings and blank lines between paragraphs",',
            '  "sources": [{"title": "Approved Source Name — Article Title", "url": "https://..."}],',
            '  "hashtags": ["#AfghanWomen", "#Afghanistan", "#HumanRights", "#AfghanWomenInExile", "#MAWIE"]',
            '}',
            'If none of the approved sources published a verified news story about Afghan women within the past 24 hours, return {"found": false}.',
        ]);
    }

    /** @param array<int, string> $recentTitles */
    private function userPrompt(array $recentTitles): string
    {
        $now = now('UTC')->format('Y-m-d H:i \U\T\C');
        $domains = implode(', ', $this->approvedDomains());
        $lines = [
            "Current date and time: {$now}.",
            "Search exclusively across these approved source domains ({$domains}) for the most significant, verified news published in the past 24 hours regarding the rights, safety, education, humanitarian conditions, asylum/exile status, or advocacy of Afghan women globally.",
            'Select the single most important verified story from the approved sources and draft the complete bilingual blog post in the required JSON format, including direct URLs from the approved sources.',
        ];

        $recentTitles = array_values(array_filter(array_map('trim', $recentTitles)));
        if ($recentTitles !== []) {
            $lines[] = 'Avoid repeating stories already published recently on our website:';
            foreach (array_slice($recentTitles, 0, 10) as $title) {
                $lines[] = '- ' . $title;
            }
        }

        return implode("\n", $lines);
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

            if (! $this->isApprovedSource($url, $title, $allowGroundingRedirect)) {
                return;
            }

            $key = strtolower(rtrim($url, '/'));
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
            $tags = ['#AfghanWomen', '#Afghanistan', '#HumanRights', '#AfghanWomenInExile', '#MAWIE'];
        }

        return implode(' ', array_slice($tags, 0, 8));
    }
}
