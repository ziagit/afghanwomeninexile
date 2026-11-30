<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SimpleXMLElement;
use Throwable;

// Fetches verified articles published in the past 24 hours directly from the
// official RSS/Atom feeds of the 11 approved sources in config/mawie.php.
class VerifiedNewsFeed
{
    private const WOMEN_PATTERN = '/\b(women|woman|girl|girls|female|gender|maternal|midwi\w*|mother|mothers|widow|widows|daughter|daughters|sister|sisters|feminist|misogyn\w*|apartheid)\b|زنان|زن\b|دختران|دختر\b|بانوان|جنسیت|مادران|بیوه|آپارتاید جنسیتی/iu';

    private const RIGHTS_PATTERN = '/\b(education|school|schools|university|universities|rights|safety|refugee|refugees|deport\w*|asylum|exile|activist|activists|protest\w*|detain\w*|arrest\w*|humanitarian|aid|health|employment|ban|banned|restriction\w*|harass\w*|violence|flog\w*|forced marriage)\b|آموزش|مکتب|دانشگاه|پوهنتون|حقوق|امنیت|پناهنده|مهاجر|اخراج|تبعید|فعال|اعتراض|بازداشت|بشردوستانه|صحت|کار|ممنوعیت|خشونت/iu';

    private const AFGHAN_PATTERN = '/\b(afghan\w*|kabul|herat|kandahar|balkh|mazar|bamyan|badakhshan|nangarhar|nimroz|helmand|ghazni|khost|taliban|hazara|tajik|pashtun|uzbek)\b|افغان\w*|کابل|هرات|قندهار|بلخ|بامیان|نیمروز|هلمند|طالبان|هزاره/iu';

    /**
     * Collect relevant articles from the past 24 hours across all configured verified feeds.
     *
     * @return array<int, array{source: string, title: string, url: string, summary: string, published_at: string, score: int}>
     */
    public function collectPast24Hours(int $hours = 24, int $limit = 15): array
    {
        $feedEntries = $this->configuredFeeds();
        if ($feedEntries === []) {
            return [];
        }

        $responses = Http::pool(function (Pool $pool) use ($feedEntries): array {
            $requests = [];
            foreach ($feedEntries as $key => $entry) {
                $requests[$key] = $pool->as($key)
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (compatible; MAWIE-NewsBot/1.0; +https://afghanwomeninexile.org)',
                        'Accept' => 'application/rss+xml, application/atom+xml, application/xml, text/xml;q=0.9, */*;q=0.8',
                    ])
                    ->timeout(12)
                    ->get($entry['feed']);
            }

            return $requests;
        });

        $cutoff = now('UTC')->subHours($hours);
        $articles = [];
        $seenUrls = [];

        foreach ($feedEntries as $key => $entry) {
            $response = $responses[$key] ?? null;
            if (! $response instanceof Response || $response->failed()) {
                continue;
            }

            foreach ($this->parseFeed($response->body(), $entry, $cutoff) as $item) {
                $urlKey = strtolower(rtrim($item['url'], '/'));
                if (isset($seenUrls[$urlKey])) {
                    continue;
                }

                $seenUrls[$urlKey] = true;
                $articles[] = $item;
            }
        }

        usort($articles, static function (array $a, array $b): int {
            return ($b['score'] <=> $a['score']) ?: strcmp($b['published_at'], $a['published_at']);
        });

        return array_slice($articles, 0, $limit);
    }

    /**
     * @return array<string, array{source: string, domains: array<int, string>, afghan_focused: bool, feed: string}>
     */
    private function configuredFeeds(): array
    {
        $groups = config('mawie.automated_news_sources', []);
        if (! is_array($groups)) {
            return [];
        }

        $entries = [];
        $index = 0;
        $regionalDomains = [];
        $globalDomains = [];

        foreach ($groups as $groupName => $sources) {
            if (! is_array($sources)) {
                continue;
            }

            foreach ($sources as $source) {
                if (! is_array($source)) {
                    continue;
                }

                $name = (string) ($source['name'] ?? '');
                $domains = array_values(array_filter(array_map('strtolower', (array) ($source['domains'] ?? []))));
                $afghanFocused = (bool) ($source['afghan_focused'] ?? false);

                if ($groupName === 'Regional outlets') {
                    $regionalDomains = array_merge($regionalDomains, $domains);
                } else {
                    $globalDomains = array_merge($globalDomains, $domains);
                }

                foreach ((array) ($source['feeds'] ?? []) as $feedUrl) {
                    $feedUrl = trim((string) $feedUrl);
                    if ($feedUrl !== '') {
                        $entries['feed_' . $index++] = [
                            'source' => $name,
                            'domains' => $domains,
                            'afghan_focused' => $afghanFocused,
                            'feed' => $feedUrl,
                        ];
                    }
                }
            }
        }

        // Supplement direct RSS feeds with 24-hour site-scoped Google News RSS queries
        // restricted strictly to our approved domains, so women's rights stories that scroll
        // past the top 10 general RSS items are still captured.
        if ($regionalDomains !== []) {
            $siteExpr = implode(' OR ', array_map(static fn (string $d): string => 'site:' . $d, array_unique($regionalDomains)));
            $entries['feed_' . $index++] = [
                'source' => '',
                'domains' => array_values(array_unique($regionalDomains)),
                'afghan_focused' => true,
                'feed' => 'https://news.google.com/rss/search?q=' . urlencode("({$siteExpr}) (Afghan OR Afghanistan OR Taliban) (women OR girls) when:1d") . '&hl=en&gl=US&ceid=US:en',
            ];
        }

        if ($globalDomains !== []) {
            $siteExpr = implode(' OR ', array_map(static fn (string $d): string => 'site:' . $d, array_unique($globalDomains)));
            $entries['feed_' . $index++] = [
                'source' => '',
                'domains' => array_values(array_unique($globalDomains)),
                'afghan_focused' => false,
                'feed' => 'https://news.google.com/rss/search?q=' . urlencode("({$siteExpr}) (Afghan OR Afghanistan) (women OR girls) when:1d") . '&hl=en&gl=US&ceid=US:en',
            ];
        }

        return $entries;
    }

    /**
     * @param  array{source: string, domains: array<int, string>, afghan_focused: bool, feed: string}  $entry
     * @return array<int, array{source: string, title: string, url: string, summary: string, published_at: string, score: int}>
     */
    private function parseFeed(string $xmlBody, array $entry, Carbon $cutoff): array
    {
        $xmlBody = trim($xmlBody);
        if ($xmlBody === '' || ! str_contains($xmlBody, '<')) {
            return [];
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlBody, SimpleXMLElement::class, LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $xml instanceof SimpleXMLElement) {
            return [];
        }

        $items = [];

        if (isset($xml->channel->item)) {
            foreach ($xml->channel->item as $node) {
                $parsed = $this->parseRssItem($node, $entry, $cutoff);
                if ($parsed !== null) {
                    $items[] = $parsed;
                }
            }
        } elseif (isset($xml->entry)) {
            foreach ($xml->entry as $node) {
                $parsed = $this->parseAtomEntry($node, $entry, $cutoff);
                if ($parsed !== null) {
                    $items[] = $parsed;
                }
            }
        }

        return $items;
    }

    /**
     * @param  array{source: string, domains: array<int, string>, afghan_focused: bool, feed: string}  $entry
     * @return array{source: string, title: string, url: string, summary: string, published_at: string, score: int}|null
     */
    private function parseRssItem(SimpleXMLElement $node, array $entry, Carbon $cutoff): ?array
    {
        $title = $this->cleanText((string) $node->title);
        $link = trim((string) $node->link);
        $pubDate = trim((string) ($node->pubDate ?: $node->children('http://purl.org/dc/elements/1.1/')->date));
        $description = $this->cleanText((string) $node->description);

        $contentEncoded = $node->children('http://purl.org/rss/1.0/modules/content/')->encoded ?? null;
        $rawHtml = (string) ($contentEncoded ?: $node->description);
        if ($contentEncoded && mb_strlen($description) < 160) {
            $description = $this->cleanText((string) $contentEncoded);
        }

        $imageUrl = $this->extractRssImageUrl($node, $rawHtml);

        $sourceName = $entry['source'];
        $sourceAttrUrl = isset($node->source) ? trim((string) $node->source['url']) : '';
        if ($sourceAttrUrl !== '' && str_contains(strtolower($link), 'news.google.com')) {
            if (! $this->urlMatchesDomains($sourceAttrUrl, $entry['domains'])) {
                return null;
            }
            if ($sourceName === '') {
                $sourceName = $this->cleanText((string) $node->source) ?: (parse_url($sourceAttrUrl, PHP_URL_HOST) ?: 'Verified Source');
            }
        } elseif (! $this->urlMatchesDomains($link, $entry['domains'])) {
            return null;
        }

        return $this->buildCandidate($title, $link, $description, $pubDate, [...$entry, 'source' => $sourceName], $cutoff, $imageUrl);
    }

    /**
     * @param  array{source: string, domains: array<int, string>, afghan_focused: bool, feed: string}  $entry
     * @return array{source: string, title: string, url: string, summary: string, published_at: string, score: int}|null
     */
    private function parseAtomEntry(SimpleXMLElement $node, array $entry, Carbon $cutoff): ?array
    {
        $title = $this->cleanText((string) $node->title);
        $link = '';
        foreach ($node->link as $linkNode) {
            $href = trim((string) $linkNode['href']);
            if ($href !== '') {
                $link = $href;
                if ((string) $linkNode['rel'] === 'alternate' || (string) $linkNode['rel'] === '') {
                    break;
                }
            }
        }

        if (! $this->urlMatchesDomains($link, $entry['domains'])) {
            return null;
        }

        $pubDate = trim((string) ($node->published ?: $node->updated));
        $rawHtml = (string) ($node->summary ?: $node->content);
        $description = $this->cleanText($rawHtml);
        $imageUrl = $this->extractRssImageUrl($node, $rawHtml);

        return $this->buildCandidate($title, $link, $description, $pubDate, $entry, $cutoff, $imageUrl);
    }

    /**
     * @param  array{source: string, domains: array<int, string>, afghan_focused: bool, feed: string}  $entry
     * @return array{source: string, title: string, url: string, summary: string, published_at: string, score: int, image_url: string|null}|null
     */
    private function buildCandidate(
        string $title,
        string $link,
        string $description,
        string $pubDate,
        array $entry,
        Carbon $cutoff,
        ?string $imageUrl = null,
    ): ?array {
        if ($title === '' || $link === '' || $pubDate === '') {
            return null;
        }

        try {
            $publishedAt = Carbon::parse($pubDate)->utc();
        } catch (Throwable) {
            return null;
        }

        if ($publishedAt->lt($cutoff)) {
            return null;
        }

        $haystack = $title . ' ' . $description;
        $mentionsWomen = (bool) preg_match(self::WOMEN_PATTERN, $haystack);
        $mentionsRights = (bool) preg_match(self::RIGHTS_PATTERN, $haystack);
        $mentionsAfghanExplicit = (bool) preg_match(self::AFGHAN_PATTERN, $haystack);
        $mentionsAfghan = $entry['afghan_focused'] || $mentionsAfghanExplicit;

        if (! $mentionsAfghan || ! $mentionsWomen) {
            return null;
        }

        $score = 10 + ($mentionsAfghanExplicit ? 10 : 0) + ($mentionsRights ? 5 : 0);

        return [
            'source' => $entry['source'],
            'title' => Str::limit($title, 220),
            'url' => $link,
            'summary' => Str::limit($description, 600),
            'published_at' => $publishedAt->toIso8601String(),
            'score' => $score,
            'image_url' => $imageUrl,
        ];
    }

    private function extractRssImageUrl(SimpleXMLElement $node, string $rawHtml): ?string
    {
        $media = $node->children('http://search.yahoo.com/mrss/');
        if (isset($media->content)) {
            foreach ($media->content as $item) {
                $url = trim((string) $item['url']);
                if ($url !== '' && preg_match('#^https?://#i', $url)) {
                    return html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }

        if (isset($media->thumbnail)) {
            $url = trim((string) $media->thumbnail['url']);
            if ($url !== '' && preg_match('#^https?://#i', $url)) {
                return html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        if (isset($node->enclosure)) {
            $type = strtolower((string) $node->enclosure['type']);
            $url = trim((string) $node->enclosure['url']);
            if ($url !== '' && preg_match('#^https?://#i', $url) && ($type === '' || str_starts_with($type, 'image/'))) {
                return html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        if ($rawHtml !== '' && preg_match('/<img[^>]+src=["\'](https?:\/\/[^"\']+)["\']/i', $rawHtml, $matches)) {
            return html_entity_decode(trim($matches[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return null;
    }

    /** @param array<int, string> $domains */
    private function urlMatchesDomains(string $url, array $domains): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }

        foreach ($domains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    private function cleanText(string $text): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? '';

        return trim($text);
    }
}
