<?php

namespace App\Support;

use App\Models\News;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Draws a news photo as a 1200 x 630 share image (the size Facebook and search previews use) with a
 * plum banner across the bottom holding the headline, a gold "News" label, the website and the logo.
 * The English banner reads left to right; the Dari one is mirrored, with the logo on the left.
 * All positions are in pixels from the image's top-left corner.
 */
class NewsBanner
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    private const PADDING = 32;

    private const LOGO = 100;

    private const MAX_LINES = 2;

    private const WEBSITE = 'afghanwomeninexile.org';

    private const COLORS = [
        'plum-dark' => '3b1f3a',
        'gold' => 'd4a86a',
        'mist' => 'e6d7e6',
        'white' => 'ffffff',
    ];

    // The website's Work Sans for English, and Noto Naskh Arabic (which has every joined Dari letter shape) for Dari.
    private const FONTS = [
        'sans' => 'WorkSans-Regular.ttf',
        'sans-bold' => 'WorkSans-SemiBold.ttf',
        'dari' => 'NotoNaskhArabic-Bold.ttf',
    ];

    public function __construct(private News $news) {}

    public static function isSupported(): bool
    {
        return function_exists('imagettftext') && function_exists('imagecreatefromstring');
    }

    // Draws both banners from the news photo and stores them on the public disk, replacing any earlier ones.
    public function save(): void
    {
        $news = $this->news;
        $previous = array_filter([$news->banner_image, $news->banner_image_fa]);
        $photo = self::isSupported() ? $this->photo() : null;

        $news->forceFill([
            'banner_image' => $photo ? $this->store($this->render($photo, (string) $news->title), 'en') : null,
            'banner_image_fa' => $photo && filled($news->title_fa) ? $this->store($this->render($photo, (string) $news->title_fa), 'fa') : null,
        ])->save();

        Storage::disk('public')->delete($previous);
    }

    public function render(GdImage $photo, string $title): string
    {
        $rtl = DariText::isRightToLeft($title);
        $image = $this->cover($photo);

        $font = $rtl ? 'dari' : 'sans-bold';
        $size = $rtl ? 38 : 36;
        $lineHeight = (int) round($size * ($rtl ? 1.6 : 1.3));
        $lines = $this->lines($title, $font, $size, self::WIDTH - self::PADDING * 3 - self::LOGO, $rtl);

        $height = self::PADDING * 2 + 42 + $lineHeight * count($lines);
        $top = self::HEIGHT - $height;

        imagefilledrectangle($image, 0, $top, self::WIDTH - 1, self::HEIGHT - 1, $this->color($image, 'plum-dark', 0.92));
        imagefilledrectangle($image, 0, $top, self::WIDTH - 1, $top + 5, $this->color($image, 'gold'));

        $logo = imagecreatefrompng(resource_path('images/card/logo-badge.png'));
        $logoX = $rtl ? self::PADDING : self::WIDTH - self::PADDING - self::LOGO;
        imagecopyresampled($image, $logo, $logoX, $top + intdiv($height - self::LOGO, 2) + 3, 0, 0, self::LOGO, self::LOGO, imagesx($logo), imagesy($logo));

        $left = $rtl ? self::PADDING * 2 + self::LOGO : self::PADDING;
        $right = $rtl ? self::WIDTH - self::PADDING : self::WIDTH - self::PADDING * 2 - self::LOGO;

        $this->label($image, $rtl, $left, $right, $top + self::PADDING - 2);

        $baseline = $top + self::PADDING + 42 + (int) round($size * ($rtl ? 1.05 : 0.95));
        foreach ($lines as $line) {
            $this->line($image, $line, $font, $size, 'white', $rtl ? $right - $this->width($line, $font, $size) : $left, $baseline);
            $baseline += $lineHeight;
        }

        ob_start();
        imagejpeg($image, null, 88);

        return ob_get_clean();
    }

    // Gold "News" tag with the website beside it, on the reading side of the banner.
    private function label(GdImage $image, bool $rtl, int $left, int $right, int $top): void
    {
        $text = $rtl ? DariText::visual('خبر') : 'NEWS';
        $font = $rtl ? 'dari' : 'sans-bold';
        $size = $rtl ? 20 : 17;
        $tagWidth = (int) round($this->width($text, $font, $size)) + 24;
        $tagX = $rtl ? $right - $tagWidth : $left;

        $this->roundedRect($image, $tagX, $top, $tagWidth, 30, 6, 'gold');
        $this->line($image, $text, $font, $size, 'plum-dark', $tagX + 12, $top + ($rtl ? 23 : 21));

        $siteWidth = $this->width(self::WEBSITE, 'sans', 17);
        $siteX = $rtl ? $tagX - 14 - $siteWidth : $tagX + $tagWidth + 14;
        $this->line($image, self::WEBSITE, 'sans', 17, 'mist', $siteX, $top + 21);
    }

    /**
     * The headline wrapped to the banner, at most two lines, ending in "…" when it is longer.
     * Dari lines come back in visual order, ready to draw.
     *
     * @return array<int, string>
     */
    private function lines(string $title, string $font, int $size, int $maxWidth, bool $rtl): array
    {
        $prepare = static fn (string $text): string => $rtl ? DariText::visual($text) : $text;
        $fits = fn (string $text): bool => $this->width($prepare($text), $font, $size) <= $maxWidth;

        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($title)) ?: [] as $word) {
            $candidate = $line === '' ? $word : $line.' '.$word;

            if ($line !== '' && ! $fits($candidate)) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $candidate;
            }
        }
        $lines[] = $line;

        if (count($lines) > self::MAX_LINES) {
            $lines = array_slice($lines, 0, self::MAX_LINES);
            $words = explode(' ', $lines[self::MAX_LINES - 1]);
            // Also drop a last word that opens a bracket the cut would leave unclosed.
            while (count($words) > 1 && (! $fits(implode(' ', $words).'…') || preg_match('/[(«\[][^)»\]]*$/u', end($words)))) {
                array_pop($words);
            }
            $lines[self::MAX_LINES - 1] = preg_replace('/[\s,.:;،؛]+$/u', '', implode(' ', $words)).'…';
        }

        return array_map($prepare, $lines);
    }

    // Photo scaled to fill the whole image, cropped evenly at the sides and a little more at the bottom than the top.
    private function cover(GdImage $photo): GdImage
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagealphablending($image, true);

        $scale = max(self::WIDTH / imagesx($photo), self::HEIGHT / imagesy($photo));
        $sourceWidth = (int) round(self::WIDTH / $scale);
        $sourceHeight = (int) round(self::HEIGHT / $scale);
        $sourceX = intdiv(imagesx($photo) - $sourceWidth, 2);
        $sourceY = (int) round((imagesy($photo) - $sourceHeight) * 0.4);

        imagecopyresampled($image, $photo, 0, 0, $sourceX, $sourceY, self::WIDTH, self::HEIGHT, $sourceWidth, $sourceHeight);

        return $image;
    }

    // Draws a line run by run: Dari letters in the Dari font, Latin letters and numbers in Work Sans.
    private function line(GdImage $image, string $text, string $font, int $size, string $color, float $x, int $baseline): void
    {
        foreach ($this->runs($text, $font) as [$run, $runFont]) {
            imagettftext($image, $this->gdSize($size), 0, (int) round($x), $baseline, $this->color($image, $color), $this->font($runFont), $run);
            $x += $this->runWidth($run, $runFont, $size);
        }
    }

    private function width(string $text, string $font, int $size): float
    {
        return array_sum(array_map(fn (array $run) => $this->runWidth($run[0], $run[1], $size), $this->runs($text, $font)));
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function runs(string $text, string $font): array
    {
        if ($font !== 'dari') {
            return [[$text, $font]];
        }

        $parts = preg_split('/([\x{0600}-\x{06FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF} ]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(
            static fn (string $part): array => [$part, preg_match('/^[\x{0600}-\x{06FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF} ]/u', $part) ? 'dari' : 'sans-bold'],
            $parts,
        );
    }

    // Distance from where a run starts to where the next one should start (GD counts trailing spaces).
    private function runWidth(string $text, string $font, int $size): float
    {
        return $text === '' ? 0 : imagettfbbox($this->gdSize($size), 0, $this->font($font), $text)[2];
    }

    // GD takes font sizes in points at 96 DPI; sizes here are the letters' height in pixels.
    private function gdSize(int $pixels): float
    {
        return $pixels * 0.75;
    }

    private function font(string $font): string
    {
        return resource_path('fonts/'.self::FONTS[$font]);
    }

    private function color(GdImage $image, string $name, float $opacity = 1): int
    {
        [$r, $g, $b] = sscanf(self::COLORS[$name], '%02x%02x%02x');

        return imagecolorallocatealpha($image, $r, $g, $b, (int) round(127 * (1 - $opacity)));
    }

    private function roundedRect(GdImage $image, int $x, int $y, int $width, int $height, int $radius, string $color): void
    {
        $fill = $this->color($image, $color);
        imagefilledrectangle($image, $x + $radius, $y, $x + $width - $radius - 1, $y + $height - 1, $fill);
        imagefilledrectangle($image, $x, $y + $radius, $x + $width - 1, $y + $height - $radius - 1, $fill);

        foreach ([[$x + $radius, $y + $radius], [$x + $width - $radius - 1, $y + $radius], [$x + $radius, $y + $height - $radius - 1], [$x + $width - $radius - 1, $y + $height - $radius - 1]] as [$cx, $cy]) {
            imagefilledellipse($image, $cx, $cy, $radius * 2, $radius * 2, $fill);
        }
    }

    private function photo(): ?GdImage
    {
        $path = $this->news->image;
        if (! $path || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        $photo = @imagecreatefromstring(Storage::disk('public')->get($path));

        return $photo instanceof GdImage ? $photo : null;
    }

    private function store(string $jpeg, string $language): string
    {
        $path = 'admin/news/banner-'.$this->news->id.'-'.$language.'-'.Str::lower(Str::random(8)).'.jpg';
        Storage::disk('public')->put($path, $jpeg);

        return $path;
    }
}
