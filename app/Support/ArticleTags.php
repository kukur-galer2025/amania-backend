<?php

namespace App\Support;

/**
 * Merapikan tag artikel: tag adalah kata kunci pendek, bukan kalimat.
 * Teks yang terlalu panjang (mis. paragraf yang tidak sengaja ditempel ke
 * kolom tag) dibuang.
 */
class ArticleTags
{
    public const MAX_TAGS = 8;
    public const MAX_LENGTH = 32;
    public const MAX_WORDS = 4;

    /**
     * Untuk input admin: buang tag yang berupa kalimat, simpan sisanya.
     *
     * @param string|array|null $raw
     */
    public static function clean($raw): array
    {
        $out = [];
        foreach (self::split($raw) as $tag) {
            if ($tag === '' || self::isSentence($tag)) continue;
            $key = mb_strtolower($tag);
            if (!isset($out[$key])) $out[$key] = $tag;
            if (count($out) >= self::MAX_TAGS) break;
        }
        return array_values($out);
    }

    /**
     * Untuk data lama: bila ada tag berupa kalimat, berarti paragraf tertempel
     * lalu terpecah di koma, sehingga seluruh daftar dianggap rusak.
     */
    public static function repair($raw): array
    {
        foreach (self::split($raw) as $tag) {
            if ($tag !== '' && self::isSentence($tag)) return [];
        }
        return self::clean($raw);
    }

    private static function split($raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        return array_map(fn ($i) => trim(preg_replace('/\s+/u', ' ', ltrim(trim((string) $i), '#'))), $items);
    }

    private static function isSentence(string $tag): bool
    {
        return mb_strlen($tag) > self::MAX_LENGTH
            || count(explode(' ', $tag)) > self::MAX_WORDS
            || preg_match('/[.!?;:—]/u', $tag) === 1;
    }
}
