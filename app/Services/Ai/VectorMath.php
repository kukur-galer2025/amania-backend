<?php

namespace App\Services\Ai;

/** Operasi vektor ringan untuk pencarian semantik (tanpa dependensi tambahan). */
final class VectorMath
{
    /** Normalisasi L2 (wajib untuk embedding berdimensi terpotong agar dot product = cosine). */
    public static function normalize(array $v): array
    {
        $sum = 0.0;
        foreach ($v as $x) {
            $sum += $x * $x;
        }
        $norm = sqrt($sum);
        if ($norm <= 0.0) {
            return $v;
        }

        return array_map(fn ($x) => $x / $norm, $v);
    }

    /** Simpan sebagai float32 little-endian lalu base64 (≈4 KB per vektor 768 dimensi). */
    public static function pack(array $v): string
    {
        return base64_encode(pack('g*', ...$v));
    }

    /** @return float[] */
    public static function unpack(string $packed): array
    {
        $bin = base64_decode($packed, true);
        if ($bin === false || $bin === '') {
            return [];
        }

        return array_values(unpack('g*', $bin));
    }

    /** Cosine antar dua vektor ternormalisasi = dot product. Dimensi tidak sama → 0. */
    public static function dot(array $a, array $b): float
    {
        $n = count($a);
        if ($n === 0 || $n !== count($b)) {
            return 0.0;
        }
        $s = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $s += $a[$i] * $b[$i];
        }

        return $s;
    }
}
