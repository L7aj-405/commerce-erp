<?php

namespace App\Services\Exports;

/**
 * Prepares Arabic and Hebrew text for Dompdf, which draws characters left to right exactly as given: Arabic letters are
 * replaced by their joined presentation forms (all in DejaVu Sans) and each line is put in visual order.
 *
 * The ordering is the part of the Unicode Bidirectional Algorithm that plain business text needs (no explicit embedding
 * or isolate controls). Lines must be cut BEFORE reordering — see lines() — or a wrapped sentence would read bottom up.
 */
class RtlText
{
    /** Code point => presentation forms: isolated, final, initial, medial. Two forms join backwards only. */
    private const FORMS = [
        0x0621 => [0xFE80],
        0x0622 => [0xFE81, 0xFE82],
        0x0623 => [0xFE83, 0xFE84],
        0x0624 => [0xFE85, 0xFE86],
        0x0625 => [0xFE87, 0xFE88],
        0x0626 => [0xFE89, 0xFE8A, 0xFE8B, 0xFE8C],
        0x0627 => [0xFE8D, 0xFE8E],
        0x0628 => [0xFE8F, 0xFE90, 0xFE91, 0xFE92],
        0x0629 => [0xFE93, 0xFE94],
        0x062A => [0xFE95, 0xFE96, 0xFE97, 0xFE98],
        0x062B => [0xFE99, 0xFE9A, 0xFE9B, 0xFE9C],
        0x062C => [0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0],
        0x062D => [0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4],
        0x062E => [0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8],
        0x062F => [0xFEA9, 0xFEAA],
        0x0630 => [0xFEAB, 0xFEAC],
        0x0631 => [0xFEAD, 0xFEAE],
        0x0632 => [0xFEAF, 0xFEB0],
        0x0633 => [0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4],
        0x0634 => [0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8],
        0x0635 => [0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC],
        0x0636 => [0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0],
        0x0637 => [0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4],
        0x0638 => [0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8],
        0x0639 => [0xFEC9, 0xFECA, 0xFECB, 0xFECC],
        0x063A => [0xFECD, 0xFECE, 0xFECF, 0xFED0],
        0x0640 => [0x0640, 0x0640, 0x0640, 0x0640],
        0x0641 => [0xFED1, 0xFED2, 0xFED3, 0xFED4],
        0x0642 => [0xFED5, 0xFED6, 0xFED7, 0xFED8],
        0x0643 => [0xFED9, 0xFEDA, 0xFEDB, 0xFEDC],
        0x0644 => [0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0],
        0x0645 => [0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4],
        0x0646 => [0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8],
        0x0647 => [0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC],
        0x0648 => [0xFEED, 0xFEEE],
        0x0649 => [0xFEEF, 0xFEF0],
        0x064A => [0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4],
        0x067E => [0xFB56, 0xFB57, 0xFB58, 0xFB59],
        0x0686 => [0xFB7A, 0xFB7B, 0xFB7C, 0xFB7D],
        0x0698 => [0xFB8A, 0xFB8B],
        0x06A9 => [0xFB8E, 0xFB8F, 0xFB90, 0xFB91],
        0x06AF => [0xFB92, 0xFB93, 0xFB94, 0xFB95],
        0x06CC => [0xFBFC, 0xFBFD, 0xFBFE, 0xFBFF],
    ];

    /** Alef following a lam => the ligature's isolated and final forms. */
    private const LAM_ALEF = [0x0622 => [0xFEF5, 0xFEF6], 0x0623 => [0xFEF7, 0xFEF8], 0x0625 => [0xFEF9, 0xFEFA], 0x0627 => [0xFEFB, 0xFEFC]];

    private const MIRRORS = ['(' => ')', ')' => '(', '[' => ']', ']' => '[', '{' => '}', '}' => '{', '<' => '>', '>' => '<', '«' => '»', '»' => '«'];

    public static function contains(string $text): bool
    {
        return preg_match('/[\p{Arabic}\p{Hebrew}]/u', $text) === 1;
    }

    /** Whether the text reads right to left as a whole (its first letter is Arabic or Hebrew). */
    public static function isRtlParagraph(string $text): bool
    {
        return preg_match('/\p{L}/u', $text, $first) === 1 && self::contains($first[0]);
    }

    /** One line, shaped and in visual order. */
    public static function visual(string $text, ?bool $rtl = null): string
    {
        if (! self::contains($text)) {
            return $text;
        }

        return self::reorder(self::shape(self::clusters($text)), $rtl ?? self::isRtlParagraph($text));
    }

    /**
     * Cuts the text into lines that fit, in reading order, then prepares each. A word wider than a line is cut between
     * characters: nothing is ever dropped.
     *
     * @param  callable(string): float  $measure  width of a prepared line, in the unit of $width
     * @return list<string>
     */
    public static function lines(string $text, float $width, callable $measure): array
    {
        $rtl = self::isRtlParagraph($text);
        $lines = [];
        $line = '';
        $fits = fn (string $candidate): bool => $measure(self::visual($candidate, $rtl)) <= $width;
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $candidate = $line === '' ? $word : $line.' '.$word;
            if ($fits($candidate)) {
                $line = $candidate;

                continue;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
            $line = $word;
            while (! $fits($line) && count($clusters = self::clusters($line)) > 1) {
                $take = count($clusters) - 1;
                while ($take > 1 && ! $fits(implode('', array_slice($clusters, 0, $take)))) {
                    $take--;
                }
                $lines[] = implode('', array_slice($clusters, 0, $take));
                $line = implode('', array_slice($clusters, $take));
            }
        }
        $lines[] = $line;

        return array_map(fn (string $value) => self::visual($value, $rtl), $lines);
    }

    /** @return list<string> a base character with the marks written on it */
    private static function clusters(string $text): array
    {
        preg_match_all('/\X/u', $text, $matches);

        return $matches[0];
    }

    /**
     * @param  list<string>  $clusters
     * @return list<string> the same text with joined Arabic forms
     */
    private static function shape(array $clusters): array
    {
        $bases = array_map(fn (string $cluster) => mb_ord(mb_substr($cluster, 0, 1)), $clusters);
        $result = [];
        $joinsForward = false;
        for ($i = 0, $count = count($clusters); $i < $count; $i++) {
            $forms = self::FORMS[$bases[$i]] ?? null;
            if ($forms === null) {
                $result[] = $clusters[$i];
                $joinsForward = false;

                continue;
            }
            $marks = mb_substr($clusters[$i], 1);
            $fromPrevious = $joinsForward && count($forms) > 1;

            $alef = $bases[$i] === 0x0644 ? (self::LAM_ALEF[$bases[$i + 1] ?? 0] ?? null) : null;
            if ($alef !== null) {
                $result[] = mb_chr($alef[$fromPrevious ? 1 : 0]).$marks.mb_substr($clusters[$i + 1], 1);
                $joinsForward = false;
                $i++;

                continue;
            }

            // A zero-width non-joiner travels with its letter and separates it from the next one.
            $toNext = count($forms) === 4 && ! str_contains($marks, "\u{200C}") && count(self::FORMS[$bases[$i + 1] ?? 0] ?? []) > 1;
            $form = match (true) {
                $fromPrevious && $toNext => 3,
                $toNext => 2,
                $fromPrevious => 1,
                default => 0,
            };
            $result[] = mb_chr($forms[$form]).$marks;
            $joinsForward = $toNext;
        }

        return $result;
    }

    /** @param  list<string>  $clusters */
    private static function reorder(array $clusters, bool $rtl): string
    {
        $types = array_map(fn (string $cluster) => match (true) {
            preg_match('/^\p{N}/u', $cluster) === 1 => 'N',
            preg_match('/^[\p{Arabic}\p{Hebrew}]/u', $cluster) === 1 && preg_match('/^\p{L}/u', $cluster) === 1 => 'R',
            preg_match('/^\p{L}/u', $cluster) === 1 => 'L',
            default => '-',
        }, $clusters);
        $count = count($types);

        // Separators inside a number belong to it: 1 000,00 – 12/11/2026 – 50 %.
        for ($i = 1; $i < $count - 1; $i++) {
            if ($types[$i] === '-' && $types[$i - 1] === 'N' && $types[$i + 1] === 'N'
                && preg_match('/^[.,:\/\-+\x{00A0}\x{202F}]$/u', $clusters[$i]) === 1) {
                $types[$i] = 'N';
            }
        }
        // A number that follows Latin text reads with it: FAC-2026-0001.
        $strong = null;
        foreach ($types as $i => $type) {
            if ($type === 'L' || $type === 'R') {
                $strong = $type;
            } elseif ($type === 'N' && $strong === 'L') {
                $types[$i] = 'L';
            }
        }
        // Neutrals take the direction shared by their neighbours, otherwise the paragraph's.
        $paragraph = $rtl ? 'R' : 'L';
        $side = fn (string $type) => $type === 'L' ? 'L' : 'R';
        for ($i = 0; $i < $count; $i++) {
            if ($types[$i] !== '-') {
                continue;
            }
            for ($end = $i; $end < $count && $types[$end] === '-'; $end++);
            $before = $i === 0 ? $paragraph : $side($types[$i - 1]);
            $after = $end === $count ? $paragraph : $side($types[$end]);
            $resolved = $before === $after ? $before : $paragraph;
            for (; $i < $end; $i++) {
                $types[$i] = $resolved;
            }
            $i--;
        }

        $levels = [];
        $strong = $paragraph;
        foreach ($types as $type) {
            if ($type === 'L' || $type === 'R') {
                $strong = $type;
            }
            $levels[] = match (true) {
                $type === 'R' => 1,
                $type === 'L' => $rtl ? 2 : 0,
                default => $rtl || $strong === 'R' ? 2 : 0,
            };
        }

        $order = array_keys($clusters);
        for ($level = 2; $level >= 1; $level--) {
            for ($i = 0; $i < $count; $i++) {
                if ($levels[$order[$i]] < $level) {
                    continue;
                }
                for ($end = $i; $end < $count && $levels[$order[$end]] >= $level; $end++);
                array_splice($order, $i, $end - $i, array_reverse(array_slice($order, $i, $end - $i)));
                $i = $end - 1;
            }
        }

        return implode('', array_map(fn (int $i) => $levels[$i] === 1 ? (self::MIRRORS[$clusters[$i]] ?? $clusters[$i]) : $clusters[$i], $order));
    }
}
