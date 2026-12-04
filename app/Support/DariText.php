<?php

namespace App\Support;

/**
 * Prepares Dari text for GD, which draws characters one by one, left to right, without joining letters.
 * Each letter is swapped for its joined shape (isolated, final, initial or medial) and the line is put in
 * visual order: Dari runs reversed, while Latin words and numbers keep reading left to right.
 */
class DariText
{
    // Presentation forms as [isolated, final, initial, medial]; letters without the last two never join the next letter.
    private const FORMS = [
        "\u{0621}" => ["\u{FE80}"],
        "\u{0622}" => ["\u{FE81}", "\u{FE82}"],
        "\u{0623}" => ["\u{FE83}", "\u{FE84}"],
        "\u{0624}" => ["\u{FE85}", "\u{FE86}"],
        "\u{0625}" => ["\u{FE87}", "\u{FE88}"],
        "\u{0626}" => ["\u{FE89}", "\u{FE8A}", "\u{FE8B}", "\u{FE8C}"],
        "\u{0627}" => ["\u{FE8D}", "\u{FE8E}"],
        "\u{0628}" => ["\u{FE8F}", "\u{FE90}", "\u{FE91}", "\u{FE92}"],
        "\u{0629}" => ["\u{FE93}", "\u{FE94}"],
        "\u{062A}" => ["\u{FE95}", "\u{FE96}", "\u{FE97}", "\u{FE98}"],
        "\u{062B}" => ["\u{FE99}", "\u{FE9A}", "\u{FE9B}", "\u{FE9C}"],
        "\u{062C}" => ["\u{FE9D}", "\u{FE9E}", "\u{FE9F}", "\u{FEA0}"],
        "\u{062D}" => ["\u{FEA1}", "\u{FEA2}", "\u{FEA3}", "\u{FEA4}"],
        "\u{062E}" => ["\u{FEA5}", "\u{FEA6}", "\u{FEA7}", "\u{FEA8}"],
        "\u{062F}" => ["\u{FEA9}", "\u{FEAA}"],
        "\u{0630}" => ["\u{FEAB}", "\u{FEAC}"],
        "\u{0631}" => ["\u{FEAD}", "\u{FEAE}"],
        "\u{0632}" => ["\u{FEAF}", "\u{FEB0}"],
        "\u{0633}" => ["\u{FEB1}", "\u{FEB2}", "\u{FEB3}", "\u{FEB4}"],
        "\u{0634}" => ["\u{FEB5}", "\u{FEB6}", "\u{FEB7}", "\u{FEB8}"],
        "\u{0635}" => ["\u{FEB9}", "\u{FEBA}", "\u{FEBB}", "\u{FEBC}"],
        "\u{0636}" => ["\u{FEBD}", "\u{FEBE}", "\u{FEBF}", "\u{FEC0}"],
        "\u{0637}" => ["\u{FEC1}", "\u{FEC2}", "\u{FEC3}", "\u{FEC4}"],
        "\u{0638}" => ["\u{FEC5}", "\u{FEC6}", "\u{FEC7}", "\u{FEC8}"],
        "\u{0639}" => ["\u{FEC9}", "\u{FECA}", "\u{FECB}", "\u{FECC}"],
        "\u{063A}" => ["\u{FECD}", "\u{FECE}", "\u{FECF}", "\u{FED0}"],
        "\u{0641}" => ["\u{FED1}", "\u{FED2}", "\u{FED3}", "\u{FED4}"],
        "\u{0642}" => ["\u{FED5}", "\u{FED6}", "\u{FED7}", "\u{FED8}"],
        "\u{0643}" => ["\u{FED9}", "\u{FEDA}", "\u{FEDB}", "\u{FEDC}"],
        "\u{0644}" => ["\u{FEDD}", "\u{FEDE}", "\u{FEDF}", "\u{FEE0}"],
        "\u{0645}" => ["\u{FEE1}", "\u{FEE2}", "\u{FEE3}", "\u{FEE4}"],
        "\u{0646}" => ["\u{FEE5}", "\u{FEE6}", "\u{FEE7}", "\u{FEE8}"],
        "\u{0647}" => ["\u{FEE9}", "\u{FEEA}", "\u{FEEB}", "\u{FEEC}"],
        "\u{0648}" => ["\u{FEED}", "\u{FEEE}"],
        "\u{0649}" => ["\u{FEEF}", "\u{FEF0}"],
        "\u{064A}" => ["\u{FEF1}", "\u{FEF2}", "\u{FEF3}", "\u{FEF4}"],
        "\u{067E}" => ["\u{FB56}", "\u{FB57}", "\u{FB58}", "\u{FB59}"], // پ
        "\u{0686}" => ["\u{FB7A}", "\u{FB7B}", "\u{FB7C}", "\u{FB7D}"], // چ
        "\u{0698}" => ["\u{FB8A}", "\u{FB8B}"], // ژ
        "\u{06A9}" => ["\u{FB8E}", "\u{FB8F}", "\u{FB90}", "\u{FB91}"], // ک
        "\u{06AF}" => ["\u{FB92}", "\u{FB93}", "\u{FB94}", "\u{FB95}"], // گ
        "\u{06C0}" => ["\u{FBA4}", "\u{FBA5}"], // ۀ
        "\u{06CC}" => ["\u{FBFC}", "\u{FBFD}", "\u{FBFE}", "\u{FBFF}"], // ی
    ];

    // Lam followed by an alef becomes one ligature: [isolated, final].
    private const LAM_ALEF = [
        "\u{0622}" => ["\u{FEF5}", "\u{FEF6}"],
        "\u{0623}" => ["\u{FEF7}", "\u{FEF8}"],
        "\u{0625}" => ["\u{FEF9}", "\u{FEFA}"],
        "\u{0627}" => ["\u{FEFB}", "\u{FEFC}"],
    ];

    private const MIRRORED = ['(' => ')', ')' => '(', '[' => ']', ']' => '[', '«' => '»', '»' => '«', '<' => '>', '>' => '<'];

    // Latin words and numbers (with the spaces and punctuation inside them) stay left to right.
    private const LEFT_TO_RIGHT = '/([A-Za-z0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9}](?:[A-Za-z0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9} .,:\/%\x{066A}+\-]*[A-Za-z0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9}%\x{066A}])?)/u';

    public static function isRightToLeft(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }

    // One line of Dari, ready to draw left to right.
    public static function visual(string $text): string
    {
        return self::reorder(self::join($text));
    }

    private static function join(string $text): string
    {
        // GD cannot place vowel marks over letters, and headlines rarely use them.
        $chars = mb_str_split(preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text) ?? $text);
        $count = count($chars);
        $shaped = '';

        for ($i = 0; $i < $count; $i++) {
            $char = $chars[$i];
            if (! isset(self::FORMS[$char])) {
                // A zero-width non-joiner only stops letters joining (as in "بازمانده‌اند"); it has nothing to draw.
                $shaped .= $char === "\u{200C}" ? '' : $char;

                continue;
            }

            $joinsPrevious = $i > 0 && isset(self::FORMS[$chars[$i - 1]][2]);

            if ($char === "\u{0644}" && isset(self::LAM_ALEF[$chars[$i + 1] ?? ''])) {
                $shaped .= self::LAM_ALEF[$chars[++$i]][$joinsPrevious ? 1 : 0];

                continue;
            }

            $joinsNext = isset(self::FORMS[$char][2], self::FORMS[$chars[$i + 1] ?? '']);
            $form = match (true) {
                $joinsPrevious && $joinsNext => 3,
                $joinsPrevious => 1,
                $joinsNext => 2,
                default => 0,
            };

            $shaped .= self::FORMS[$char][$form] ?? self::FORMS[$char][0];
        }

        return $shaped;
    }

    // Right-to-left line order: runs reversed, Dari runs read backwards, Latin and number runs left as they are.
    private static function reorder(string $text): string
    {
        $runs = preg_split(self::LEFT_TO_RIGHT, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        $visual = '';
        foreach (array_reverse($runs) as $run) {
            // Only the captured Latin and number runs start with a letter or digit; everything else is Dari.
            $visual .= preg_match('/^[A-Za-z0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', $run)
                ? $run
                : implode('', array_map(
                    static fn (string $char): string => self::MIRRORED[$char] ?? $char,
                    array_reverse(mb_str_split($run)),
                ));
        }

        return $visual;
    }
}
