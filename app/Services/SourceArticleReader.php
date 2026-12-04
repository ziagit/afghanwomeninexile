<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

// Fetches a cited source article and pulls out its readable text (headline, description and
// paragraphs), following redirects so Google grounding links resolve to the real article URL.
class SourceArticleReader
{
    private const MAX_CHARS = 6000;

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36';

    /**
     * @return array{url: string, text: string}|null  The final article URL and its text, or null when unreadable.
     */
    public function read(string $url): ?array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        // Google News RSS links only redirect via JavaScript, so there is nothing to read.
        if ($host === '' || $host === 'news.google.com') {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
            ])
                ->timeout(15)
                ->get($url);
        } catch (Throwable) {
            return null;
        }

        if ($response->failed()) {
            return null;
        }

        $finalUrl = (string) ($response->effectiveUri() ?? $url);
        $text = $this->extractText($response->body());

        return $text === '' ? null : ['url' => $finalUrl, 'text' => $text];
    }

    private function extractText(string $html): string
    {
        $html = preg_replace('#<(script|style|noscript|svg|nav|footer|header|aside|form)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;

        $parts = [];

        // Meta tags describe this article, so read them before narrowing to the story body.
        if (preg_match('/<meta[^>]+(?:property|name)=["\'](?:og:description|description)["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $match)) {
            $description = $this->clean($match[1]);
        }

        if (preg_match('/<meta[^>]+(?:property|name)=["\']article:published_time["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $match)) {
            $published = 'Published: ' . $this->clean($match[1]);
        }

        $html = $this->mainArticle($html) ?? $html;

        if (preg_match('#<h1\b[^>]*>(.*?)</h1>#is', $html, $match)) {
            $parts[] = $this->clean($match[1]);
        }

        $parts[] = $description ?? '';
        $parts[] = $published ?? '';

        if (preg_match_all('#<p\b[^>]*>(.*?)</p>#is', $html, $matches)) {
            foreach ($matches[1] as $paragraph) {
                $paragraph = $this->clean($paragraph);
                // Skip menu items, captions and cookie notices; real paragraphs are sentences.
                if (mb_strlen($paragraph) >= 60) {
                    $parts[] = $paragraph;
                }
            }
        }

        $parts = array_values(array_unique(array_filter($parts)));

        return Str::limit(implode("\n\n", $parts), self::MAX_CHARS, '');
    }

    /**
     * The story's own part of the page: from the first top-level <article> up to the next
     * <article> that holds another full story (sites often append "next story" blocks), with
     * related-story cards removed, so text from other stories is never mixed in.
     */
    private function mainArticle(string $html): ?string
    {
        $spans = $this->articleSpans($html);
        if ($spans === []) {
            return null;
        }

        $start = $spans[0][0];
        $end = strlen($html);

        foreach (array_slice($spans, 1) as [$spanStart, $spanEnd]) {
            if ($this->hasStoryParagraph(substr($html, $spanStart, $spanEnd - $spanStart))) {
                $end = $spanStart;
                break;
            }
        }

        // Keep the main article's tags so its own nested cards are found and removed as well.
        $region = substr($html, $start, $end - $start);
        $mainLength = $spans[0][1] - $start;
        $main = substr($region, 0, $mainLength);
        $inner = preg_replace('#^<article\b[^>]*>|</article>$#i', '', $main) ?? $main;

        return $this->withoutArticles($inner) . $this->withoutArticles(substr($region, $mainLength));
    }

    /**
     * Start and end offsets of every top-level <article> element.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function articleSpans(string $html): array
    {
        if (! preg_match_all('#<(/?)article\b[^>]*>#i', $html, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [];
        }

        $spans = [];
        $depth = 0;
        $start = 0;

        foreach ($tags as $tag) {
            [$text, $offset] = $tag[0];

            if ($tag[1][0] !== '/') {
                if ($depth++ === 0) {
                    $start = $offset;
                }
            } elseif ($depth > 0 && --$depth === 0) {
                $spans[] = [$start, $offset + strlen($text)];
            }
        }

        return $spans;
    }

    private function withoutArticles(string $html): string
    {
        $result = '';
        $cursor = 0;

        foreach ($this->articleSpans($html) as [$start, $end]) {
            $result .= substr($html, $cursor, $start - $cursor);
            $cursor = $end;
        }

        return $result . substr($html, $cursor);
    }

    private function hasStoryParagraph(string $html): bool
    {
        if (! preg_match_all('#<p\b[^>]*>(.*?)</p>#is', $html, $matches)) {
            return false;
        }

        foreach ($matches[1] as $paragraph) {
            if (mb_strlen($this->clean($paragraph)) >= 60) {
                return true;
            }
        }

        return false;
    }

    private function clean(string $fragment): string
    {
        $text = html_entity_decode(strip_tags($fragment), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
