<?php

namespace App\Services\Ai;

/**
 * Pemecah teks rekursif (setara RecursiveCharacterTextSplitter): coba pisah pada pembatas paling "alami" dulu
 * (paragraf → baris → kalimat → spasi), gabungkan menjadi potongan ≤ $size karakter dengan tumpang-tindih ($overlap)
 * agar makna di batas potongan tidak terputus.
 */
class TextChunker
{
    private const SEPARATORS = ["\n\n", "\n", '. ', '? ', '! ', '; ', ', ', ' '];

    /** @return string[] */
    public function split(string $text, int $size = 600, int $overlap = 100): array
    {
        $text = trim(preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', $text)) ?? '');
        if ($text === '') {
            return [];
        }
        if (mb_strlen($text) <= $size) {
            return [$text];
        }

        $pieces = $this->recurse($text, $size, self::SEPARATORS);

        // Gabungkan potongan kecil sampai mendekati $size, sisakan $overlap karakter terakhir sebagai awal potongan berikutnya.
        $chunks = [];
        $current = '';
        foreach ($pieces as $piece) {
            $candidate = $current === '' ? $piece : $current . ' ' . $piece;
            if (mb_strlen($candidate) <= $size) {
                $current = $candidate;
                continue;
            }
            if ($current !== '') {
                $chunks[] = trim($current);
                $tail = $overlap > 0 ? mb_substr($current, -$overlap) : '';
                // mulai tail pada batas kata agar tidak memotong kata
                $tail = preg_replace('/^\S*\s/u', '', $tail) ?? $tail;
                $current = trim($tail . ' ' . $piece);
            } else {
                $current = $piece;
            }
        }
        if (trim($current) !== '') {
            $chunks[] = trim($current);
        }

        return array_values(array_filter($chunks, fn ($c) => $c !== ''));
    }

    /** @return string[] */
    private function recurse(string $text, int $size, array $separators): array
    {
        if (mb_strlen($text) <= $size) {
            return [$text];
        }
        $sep = array_shift($separators);
        if ($sep === null) {
            // tak ada pembatas lagi: potong keras
            return mb_str_split($text, $size);
        }

        $parts = array_values(array_filter(explode($sep, $text), fn ($p) => trim($p) !== ''));
        if (count($parts) <= 1) {
            return $this->recurse($text, $size, $separators);
        }

        $out = [];
        foreach ($parts as $i => $part) {
            $part = trim($part) . (in_array($sep, ['. ', '? ', '! '], true) && $i < count($parts) - 1 ? trim($sep) : '');
            array_push($out, ...($part !== '' ? $this->recurse($part, $size, $separators) : []));
        }

        return $out;
    }
}
