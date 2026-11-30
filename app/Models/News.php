<?php

namespace App\Models;

use App\Models\Concerns\HasDariTranslation;
use Illuminate\Database\Eloquent\Model;

class News extends Model
{
    use HasDariTranslation;

    protected $fillable = [
        'title',
        'title_fa',
        'body',
        'body_fa',
        'sources',
        'hashtags',
        'is_automated',
        'image',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'date',
            'sources' => 'array',
            'is_automated' => 'boolean',
        ];
    }

    /**
     * Narrative paragraphs (excluding section headings) for excerpts and plain-text summaries.
     *
     * @return array<int, string>
     */
    public function paragraphs(): array
    {
        return array_values(array_map(
            static fn (array $block): string => $block['text'],
            array_filter(
                $this->contentBlocks(),
                static fn (array $block): bool => $block['type'] === 'paragraph',
            ),
        ));
    }

    /**
     * Structured headings and paragraphs parsed from the localized body text.
     *
     * @return array<int, array{type: 'heading'|'paragraph', text: string}>
     */
    public function contentBlocks(?string $raw = null): array
    {
        $source = trim((string) ($raw ?? $this->translated('body')));
        if ($source === '') {
            return [];
        }

        $chunks = preg_split("/\R{2,}/", $source) ?: [];
        $blocks = [];

        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }

            if (preg_match('/^#{1,4}\s+(.+)$/u', $chunk, $matches)) {
                $heading = trim($matches[1]);
                if ($heading !== '') {
                    $blocks[] = ['type' => 'heading', 'text' => $heading];
                }

                continue;
            }

            // Support a single heading line immediately followed by a paragraph line.
            $lines = preg_split("/\R/", $chunk) ?: [];
            if (count($lines) > 1 && preg_match('/^#{1,4}\s+(.+)$/u', trim($lines[0]), $matches)) {
                $heading = trim($matches[1]);
                if ($heading !== '') {
                    $blocks[] = ['type' => 'heading', 'text' => $heading];
                }

                $rest = trim(implode("\n", array_slice($lines, 1)));
                if ($rest !== '') {
                    $blocks[] = ['type' => 'paragraph', 'text' => $rest];
                }

                continue;
            }

            $blocks[] = ['type' => 'paragraph', 'text' => $chunk];
        }

        return $blocks;
    }

    /**
     * Normalized credible source entries with safe http/https URLs.
     *
     * @return array<int, array{title: string, url: string}>
     */
    public function credibleSources(): array
    {
        $sources = is_array($this->sources) ? $this->sources : [];
        $valid = [];

        foreach ($sources as $source) {
            if (! is_array($source)) {
                continue;
            }

            $url = trim((string) ($source['url'] ?? ''));
            $title = trim((string) ($source['title'] ?? ''));

            if ($url === '' || ! preg_match('#^https?://#i', $url)) {
                continue;
            }

            $valid[] = [
                'title' => $title !== '' ? $title : (parse_url($url, PHP_URL_HOST) ?: $url),
                'url' => $url,
            ];
        }

        return $valid;
    }

    /**
     * Individual hashtags parsed from the hashtags string.
     *
     * @return array<int, string>
     */
    public function hashtagList(): array
    {
        $raw = trim((string) $this->hashtags);
        if ($raw === '') {
            return [];
        }

        $tokens = preg_split('/[\s,]+/u', $raw) ?: [];
        $tags = [];

        foreach ($tokens as $token) {
            $token = ltrim(trim($token), '#');
            if ($token === '') {
                continue;
            }

            $tag = '#' . $token;
            if (! in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }

        return $tags;
    }
}

