<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Normalisasi & tokenisasi teks berbahasa Indonesia/Inggris untuk pencarian dan kemiripan konten.
 */
class TextNormalizer
{
    /** Kata umum yang tidak membantu membedakan isi. */
    private const STOPWORDS = [
        'dan', 'di', 'ke', 'dari', 'yang', 'untuk', 'dengan', 'atau', 'pada', 'dalam', 'ini', 'itu', 'para', 'oleh',
        'secara', 'sebagai', 'akan', 'agar', 'bagi', 'tentang', 'adalah', 'jadi', 'serta', 'kita', 'anda', 'kamu',
        'the', 'of', 'and', 'a', 'an', 'to', 'in', 'for', 'on', 'with', 'by', 'from', 'your', 'how',
    ];

    /** Huruf kecil, tanpa aksen/HTML; "e-book" → "ebook", "Next.js" → "nextjs". */
    public static function normalize(?string $text): string
    {
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = Str::lower(Str::ascii($text));
        $text = preg_replace('/(?<=[a-z0-9])[-.](?=[a-z0-9])/', '', $text);
        $text = preg_replace('/[^a-z0-9]+/', ' ', $text);

        return trim(preg_replace('/\s+/', ' ', $text));
    }

    /** @return string[] token unik tanpa stopword, minimal 2 karakter */
    public static function tokens(?string $text, bool $keepStopwords = false): array
    {
        $normalized = self::normalize($text);
        if ($normalized === '') return [];

        $out = [];
        foreach (explode(' ', $normalized) as $tok) {
            if (strlen($tok) < 2) continue;
            if (!$keepStopwords && in_array($tok, self::STOPWORDS, true)) continue;
            $out[$tok] = true;
        }

        return array_keys($out);
    }

    /** Jarak Damerau-Levenshtein (transposisi dua huruf bertetangga = 1 kesalahan, mis. "googel"). */
    public static function editDistance(string $a, string $b, int $max = 3): int
    {
        if ($a === $b) return 0;
        $la = strlen($a);
        $lb = strlen($b);
        if (abs($la - $lb) > $max) return $max + 1;

        $d = [];
        for ($i = 0; $i <= $la; $i++) $d[$i][0] = $i;
        for ($j = 0; $j <= $lb; $j++) $d[0][$j] = $j;

        for ($i = 1; $i <= $la; $i++) {
            $rowMin = PHP_INT_MAX;
            for ($j = 1; $j <= $lb; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
                }
                $rowMin = min($rowMin, $d[$i][$j]);
            }
            if ($rowMin > $max) return $max + 1;
        }

        return $d[$la][$lb];
    }

    /** Batas salah ketik yang ditoleransi menurut panjang kata. */
    public static function allowedTypos(int $length): int
    {
        return $length <= 3 ? 0 : ($length <= 6 ? 1 : 2);
    }

    /** Kemiripan Jaccard dua himpunan token (0..1). */
    public static function jaccard(array $a, array $b): float
    {
        if (!$a || !$b) return 0.0;
        $inter = count(array_intersect($a, $b));
        $union = count(array_unique(array_merge($a, $b)));

        return $union ? $inter / $union : 0.0;
    }
}
