<?php

namespace App\Services;

use GdImage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

// Fetches the lead photo (og:image / twitter:image or RSS media image) from a verified
// source article, validates and optimizes it as a JPEG via GD, and saves it on the public disk.
class SourceImageDownloader
{
    private const MIN_WIDTH = 250;

    private const MIN_HEIGHT = 150;

    private const MAX_WIDTH = 1200;

    private const MAX_DOWNLOAD_BYTES = 6 * 1024 * 1024;

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36';

    /**
     * Download and store the first valid lead photo found from the cited sources or RSS image URLs.
     *
     * @param  array<int, array{title: string, url: string}>  $sources
     * @param  array<int, string>  $fallbackImageUrls
     */
    public function downloadFromSources(array $sources, array $fallbackImageUrls = []): ?string
    {
        foreach ($this->discoverImageUrls($sources, $fallbackImageUrls) as $imageUrl) {
            $stored = $this->downloadAndStore($imageUrl);
            if ($stored !== null) {
                return $stored;
            }
        }

        return null;
    }

    /**
     * Discover candidate lead image URLs without downloading them.
     *
     * @param  array<int, array{title: string, url: string}>  $sources
     * @param  array<int, string>  $fallbackImageUrls
     * @return array<int, string>
     */
    public function discoverImageUrls(array $sources, array $fallbackImageUrls = []): array
    {
        $urls = [];
        $seen = [];

        $add = static function (string $url) use (&$urls, &$seen): void {
            $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($url === '' || ! preg_match('#^https?://#i', $url)) {
                return;
            }

            $key = strtolower($url);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $urls[] = $url;
            }
        };

        foreach ($sources as $source) {
            $pageUrl = trim((string) ($source['url'] ?? ''));
            if ($pageUrl === '' || ! preg_match('#^https?://#i', $pageUrl)) {
                continue;
            }

            $host = strtolower((string) parse_url($pageUrl, PHP_URL_HOST));
            if (in_array($host, ['news.google.com', 'vertexaisearch.cloud.google.com'], true)) {
                continue;
            }

            foreach ($this->extractMetaImageUrls($pageUrl) as $metaUrl) {
                $add($metaUrl);
            }
        }

        foreach ($fallbackImageUrls as $fallbackUrl) {
            $add((string) $fallbackUrl);
        }

        return $urls;
    }

    /** @return array<int, string> */
    private function extractMetaImageUrls(string $pageUrl): array
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
            ])
                ->timeout(10)
                ->get($pageUrl);
        } catch (Throwable) {
            return [];
        }

        if ($response->failed()) {
            return [];
        }

        $html = substr($response->body(), 0, 120000);
        $patterns = [
            '/<meta[^>]+(?:property|name)=["\'](?:og:image:secure_url|og:image|twitter:image:src|twitter:image)["\'][^>]+content=["\']([^"\']+)["\']/i',
            '/<meta[^>]+content=["\']([^"\']+)["\'][^>]+(?:property|name)=["\'](?:og:image:secure_url|og:image|twitter:image:src|twitter:image)["\']/i',
        ];

        $found = [];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $html, $matches)) {
                foreach ($matches[1] as $rawUrl) {
                    $resolved = $this->resolveUrl($rawUrl, $pageUrl);
                    if ($resolved !== null) {
                        $found[] = $resolved;
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    private function downloadAndStore(string $imageUrl): ?string
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'image/jpeg,image/png,image/webp,image/*;q=0.8',
            ])
                ->timeout(15)
                ->get($imageUrl);
        } catch (Throwable $exception) {
            Log::info('Could not download source news image', ['url' => $imageUrl, 'error' => $exception->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            return null;
        }

        $bytes = $response->body();
        if ($bytes === '' || strlen($bytes) > self::MAX_DOWNLOAD_BYTES) {
            return null;
        }

        $jpeg = $this->processImageToJpeg($bytes);
        if ($jpeg === null) {
            return null;
        }

        $path = 'admin/news/auto-' . now('UTC')->format('Ymd') . '-' . Str::lower(Str::random(10)) . '.jpg';
        Storage::disk('public')->put($path, $jpeg);

        return $path;
    }

    private function processImageToJpeg(string $bytes): ?string
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);

        if ($width < self::MIN_WIDTH || $height < self::MIN_HEIGHT) {
            imagedestroy($image);

            return null;
        }

        $targetWidth = $width;
        $targetHeight = $height;

        if ($width > self::MAX_WIDTH) {
            $targetWidth = self::MAX_WIDTH;
            $targetHeight = max(1, (int) round($height * (self::MAX_WIDTH / $width)));
        }

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($image);

        ob_start();
        imagejpeg($canvas, null, 85);
        $output = ob_get_clean();
        imagedestroy($canvas);

        return is_string($output) && $output !== '' ? $output : null;
    }

    private function resolveUrl(string $rawUrl, string $baseUrl): ?string
    {
        $url = trim(html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($url === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        $parts = parse_url($baseUrl);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        if ($host === '') {
            return null;
        }

        if (str_starts_with($url, '//')) {
            return $scheme . ':' . $url;
        }

        if (str_starts_with($url, '/')) {
            return $scheme . '://' . $host . $url;
        }

        return $scheme . '://' . $host . '/' . ltrim($url, '/');
    }
}
