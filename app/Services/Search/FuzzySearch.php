<?php

namespace App\Services\Search;

use App\Services\Recommend\Catalog;
use App\Services\Recommend\Popularity;
use App\Support\TextNormalizer;

/**
 * Pencarian tahan salah ketik.
 *
 *  - Setiap kata kueri dicocokkan ke kosakata katalog: sama persis, awalan ("mark" → "marketing"),
 *    atau salah ketik (jarak Damerau-Levenshtein ≤ 1–2 sesuai panjang kata, mis. "googel" → "google").
 *  - Bobot bidang: judul > kategori/topik > penulis > isi; kata langka bernilai lebih (IDF).
 *  - Peringkat akhir ditambah sedikit skor popularitas, dan event yang belum lewat didahulukan.
 *  - Bila ada kata yang dikoreksi, kembalikan saran "Mungkin maksud Anda".
 */
class FuzzySearch
{
    private const FIELDS = ['title_tokens' => 3.0, 'meta_tokens' => 2.0, 'author_tokens' => 1.2, 'body_tokens' => 0.6];

    /**
     * @param string[]|null $types batasi tipe
     * @return array{query:string, suggestion:?string, results:array<string, array>, total:int}
     */
    public function search(string $query, ?array $types = null, int $perType = 5): array
    {
        $types ??= Catalog::TYPES;
        $qTokens = TextNormalizer::tokens($query) ?: TextNormalizer::tokens($query, true);
        $empty = ['query' => $query, 'suggestion' => null, 'results' => array_fill_keys($types, []), 'total' => 0];
        if (!$qTokens) return $empty;
        $qTokens = array_slice($qTokens, 0, 8);

        $items = array_filter(Catalog::items(), fn ($i) => in_array($i['type'], $types, true));
        if (!$items) return $empty;

        // Kosakata & document frequency (judul + kategori/topik).
        $df = [];
        $vocab = [];
        foreach ($items as $item) {
            foreach (array_unique(array_merge($item['title_tokens'], $item['meta_tokens'])) as $t) {
                $df[$t] = ($df[$t] ?? 0) + 1;
            }
            foreach (self::FIELDS as $field => $_) {
                foreach ($item[$field] as $t) $vocab[$t] = true;
            }
        }
        $n = count($items);

        // Nilai kecocokan tiap kata kueri terhadap setiap kata kosakata (dihitung sekali).
        $matches = [];
        foreach ($qTokens as $qt) {
            $matches[$qt] = [];
            foreach ($vocab as $vt => $_) {
                $m = $this->tokenMatch($qt, (string) $vt);
                if ($m > 0) $matches[$qt][$vt] = $m;
            }
        }

        $pop = Popularity::map();
        $maxPop = max([1.0, ...array_column(array_values($pop), 'score')]);
        $phrase = TextNormalizer::normalize($query);

        $candidates = [];
        foreach ($items as $key => $item) {
            $score = 0.0;
            $matched = 0;
            foreach ($qTokens as $qt) {
                $best = 0.0;
                $bestToken = null;
                foreach (self::FIELDS as $field => $weight) {
                    foreach ($item[$field] as $t) {
                        $m = ($matches[$qt][$t] ?? 0) * $weight;
                        if ($m > $best) { $best = $m; $bestToken = $t; }
                    }
                }
                if ($best > 0) {
                    $matched++;
                    $idf = log(1 + $n / (1 + ($df[$bestToken] ?? 0)));
                    $score += $best * (0.5 + $idf);
                }
            }

            $coverage = $matched / count($qTokens);
            if ($coverage < 0.5) continue;

            $score *= $coverage ** 2;
            if ($phrase !== '' && str_contains(TextNormalizer::normalize($item['title']), $phrase)) $score += 4;
            $score += 1.5 * (($pop[$key]['score'] ?? 0) / $maxPop);
            if ($item['type'] === 'event' && $item['available']) $score += 1.0;

            $candidates[] = [$item['type'], $key, $score, $coverage];
        }

        // Utamakan hasil yang memuat semua kata; bila tidak ada sama sekali, tampilkan yang memuat sebagian.
        $needed = count($qTokens) <= 2 ? 1.0 : 0.6;
        $strict = array_filter($candidates, fn ($c) => $c[3] >= $needed);
        $scored = [];
        foreach ($strict ?: $candidates as [$type, $key, $score]) {
            $scored[$type][$key] = $score;
        }

        $results = array_fill_keys($types, []);
        $total = 0;
        foreach ($scored as $type => $list) {
            arsort($list);
            $total += count($list);
            foreach (array_slice($list, 0, $perType, true) as $key => $s) {
                $results[$type][] = Catalog::card($items[$key], ['score' => round($s, 3)]);
            }
        }

        return [
            'query' => $query,
            'suggestion' => $this->suggest($qTokens, $df + array_fill_keys(array_keys($vocab), 0)),
            'results' => $results,
            'total' => $total,
        ];
    }

    /** Daftar id yang cocok untuk satu tipe, urut relevansi (dipakai endpoint daftar event). */
    public function ids(string $query, string $type, int $limit = 100): array
    {
        $r = $this->search($query, [$type], $limit);

        return array_map(fn ($c) => $c['id'], $r['results'][$type] ?? []);
    }

    /** 0 = tidak cocok; 1 = sama persis; di antaranya awalan atau salah ketik. */
    private function tokenMatch(string $q, string $t): float
    {
        if ($q === $t) return 1.0;
        $lq = strlen($q);
        $lt = strlen($t);

        if ($lq >= 2 && $lt > $lq && str_starts_with($t, $q)) {
            return 0.85 - min(0.25, ($lt - $lq) * 0.02);   // "mark" → "marketing"
        }
        if ($lt >= 4 && $lq > $lt && str_starts_with($q, $t)) {
            return 0.6;                                    // "marketingnya" → "marketing"
        }

        $allowed = TextNormalizer::allowedTypos($lq);
        if ($allowed === 0) return 0.0;
        if ($q[0] !== $t[0] && $allowed < 2) return 0.0;  // salah ketik huruf pertama jarang; hemat hitungan

        $d = TextNormalizer::editDistance($q, $t, $allowed);
        if ($d <= $allowed) return $d === 1 ? 0.7 : 0.5;

        // Kata kueri belum selesai diketik tetapi sudah salah ketik ("markt" → "marketing").
        if ($lq >= 4 && $lt > $lq) {
            $d = TextNormalizer::editDistance($q, substr($t, 0, $lq), 1);
            if ($d <= 1) return 0.55;
        }

        return 0.0;
    }

    /** Saran ejaan: ganti kata yang tidak dikenal dengan kata kosakata terdekat (yang paling sering muncul). */
    private function suggest(array $qTokens, array $df): ?string
    {
        $changed = false;
        $out = [];
        foreach ($qTokens as $qt) {
            if (isset($df[$qt]) || strlen($qt) < 4) { $out[] = $qt; continue; }

            // Awalan dari kata yang dikenal bukan salah ketik.
            $isPrefix = false;
            foreach ($df as $vt => $_) {
                if (str_starts_with((string) $vt, $qt)) { $isPrefix = true; break; }
            }
            if ($isPrefix) { $out[] = $qt; continue; }

            $best = null;
            $bestD = PHP_INT_MAX;
            $bestF = 0;
            $allowed = TextNormalizer::allowedTypos(strlen($qt));
            foreach ($df as $vt => $freq) {
                $d = TextNormalizer::editDistance($qt, (string) $vt, $allowed);
                if ($d <= $allowed && ($d < $bestD || ($d === $bestD && $freq > $bestF))) {
                    $best = (string) $vt; $bestD = $d; $bestF = $freq;
                }
            }
            if ($best !== null) { $out[] = $best; $changed = true; } else { $out[] = $qt; }
        }

        return $changed ? implode(' ', $out) : null;
    }
}
