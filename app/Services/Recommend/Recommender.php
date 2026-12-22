<?php

namespace App\Services\Recommend;

use App\Support\TextNormalizer;
use Illuminate\Support\Facades\DB;

/**
 * Menyusun rekomendasi dengan tiga lapis:
 *  1. bought_together — aturan asosiasi Apriori (data pembelian nyata),
 *  2. similar         — kemiripan konten (kata judul, kategori, topik) bila data pembelian belum cukup,
 *  3. popular         — skor popularitas sebagai pengisi terakhir.
 */
class Recommender
{
    /** Tipe yang direkomendasikan untuk setiap halaman. */
    private const TARGETS = [
        'eproduct' => ['eproduct', 'course', 'event'],
        'course'   => ['course', 'eproduct', 'event'],
        'event'    => ['event', 'eproduct', 'course'],
        'article'  => ['article'],
    ];

    /** @return array<int, array> kartu rekomendasi */
    public function forItem(string $type, int $id, ?int $userId = null, int $limit = 4): array
    {
        $items = Catalog::items();
        $source = $items[Catalog::key($type, $id)] ?? null;
        if (!$source) return [];

        $exclude = array_flip(array_merge([$source['key']], Catalog::ownedBy($userId)));
        $targets = self::TARGETS[$type] ?? [$type];

        $picked = $this->fromRules([$source['key']], $items, $exclude, $targets, $limit);

        return $this->fill($picked, [$source], $items, $exclude, $targets, $limit);
    }

    /** Rekomendasi untuk keranjang: gabungan aturan dari semua isi keranjang. */
    public function forCart(int $userId, int $limit = 4): array
    {
        $items = Catalog::items();
        $cartKeys = DB::table('carts')->where('user_id', $userId)->pluck('e_product_id')
            ->map(fn ($id) => Catalog::key('eproduct', $id))->all();

        $exclude = array_flip(array_merge($cartKeys, Catalog::ownedBy($userId)));
        $sources = array_values(array_filter(array_map(fn ($k) => $items[$k] ?? null, $cartKeys)));
        // Keranjang hanya menampung e-produk, jadi saran juga e-produk agar bisa langsung ditambahkan.
        $targets = ['eproduct'];

        $picked = $this->fromRules($cartKeys, $items, $exclude, $targets, $limit);

        return $this->fill($picked, $sources, $items, $exclude, $targets, $limit);
    }

    private function fromRules(array $sourceKeys, array $items, array $exclude, array $targets, int $limit): array
    {
        if (!$sourceKeys) return [];

        $rows = DB::table('item_associations')
            ->where(function ($q) use ($sourceKeys) {
                foreach ($sourceKeys as $k) {
                    [$t, $i] = explode(':', $k);
                    $q->orWhere(fn ($w) => $w->where('type_a', $t)->where('id_a', (int) $i));
                }
            })
            ->get();

        // Satu item bisa disarankan oleh beberapa isi keranjang: skornya dijumlahkan.
        $agg = [];
        foreach ($rows as $r) {
            $key = Catalog::key($r->type_b, $r->id_b);
            if (isset($exclude[$key]) || !in_array($r->type_b, $targets, true)) continue;
            $item = $items[$key] ?? null;
            if (!$item || !$item['available']) continue;

            $score = (float) $r->confidence * (1 + log(max(1.0, (float) $r->lift)));
            $agg[$key] ??= ['score' => 0, 'confidence' => 0, 'co_count' => 0];
            $agg[$key]['score'] += $score;
            $agg[$key]['confidence'] = max($agg[$key]['confidence'], (float) $r->confidence);
            $agg[$key]['co_count'] = max($agg[$key]['co_count'], (int) $r->co_count);
        }
        uasort($agg, fn ($a, $b) => $b['score'] <=> $a['score']);

        $out = [];
        foreach (array_slice($agg, 0, $limit, true) as $key => $m) {
            $out[$key] = Catalog::card($items[$key], [
                'reason' => 'bought_together',
                'confidence' => round($m['confidence'], 2),
                'co_count' => $m['co_count'],
            ]);
        }

        return $out;
    }

    /** Lengkapi slot yang kosong dengan item serupa, lalu item populer. */
    private function fill(array $picked, array $sources, array $items, array $exclude, array $targets, int $limit): array
    {
        if (count($picked) >= $limit) return array_values($picked);

        $pop = Popularity::map();
        $maxPop = max([1.0, ...array_column(array_values($pop), 'score')]);
        $primary = $targets[0];

        $similar = [];
        $popular = [];
        foreach ($items as $key => $item) {
            if (isset($exclude[$key]) || isset($picked[$key]) || !$item['available']) continue;
            if (!in_array($item['type'], $targets, true)) continue;

            $popNorm = ($pop[$key]['score'] ?? 0) / $maxPop;
            $sim = 0.0;
            foreach ($sources as $s) {
                $sim = max($sim, $this->similarity($s, $item));
            }
            // Item dengan tipe yang sama sedikit diutamakan (pembaca e-book lebih relevan diberi e-book).
            $typeBoost = $item['type'] === $primary ? 0.05 : 0;

            if ($sim >= 0.12) {
                $similar[$key] = $sim + 0.15 * $popNorm + $typeBoost;
            } else {
                $popular[$key] = $popNorm + $typeBoost;
            }
        }
        arsort($similar);
        arsort($popular);

        foreach ($similar as $key => $_) {
            if (count($picked) >= $limit) break;
            $picked[$key] = Catalog::card($items[$key], ['reason' => 'similar']);
        }
        foreach ($popular as $key => $_) {
            if (count($picked) >= $limit) break;
            // Untuk artikel, isi dengan artikel populer/terbaru; untuk lainnya hanya yang benar-benar punya skor.
            $picked[$key] = Catalog::card($items[$key], ['reason' => 'popular']);
        }

        return array_values($picked);
    }

    /** Kemiripan konten 0..1 dari kata judul, kategori/topik, dan sebagian isi. */
    public function similarity(array $a, array $b): float
    {
        $title = TextNormalizer::jaccard($a['title_tokens'], $b['title_tokens']);
        $meta = TextNormalizer::jaccard($a['meta_tokens'], $b['meta_tokens']);
        $body = TextNormalizer::jaccard(
            array_merge($a['title_tokens'], $a['body_tokens']),
            array_merge($b['title_tokens'], $b['body_tokens'])
        );
        $sameCategory = $a['type'] === $b['type'] && $a['category_id'] && $a['category_id'] === $b['category_id'] ? 1 : 0;

        return 0.45 * $title + 0.2 * $meta + 0.15 * $body + 0.2 * $sameCategory;
    }
}
