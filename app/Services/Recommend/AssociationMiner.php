<?php

namespace App\Services\Recommend;

use Illuminate\Support\Facades\DB;

/**
 * Algoritma Apriori untuk aturan asosiasi "yang membeli A juga membeli B".
 *
 * Transaksi = semua item yang dimiliki satu pengguna (lihat Catalog::userBaskets).
 *  - support(A∪B)   = jumlah pengguna yang memiliki A dan B / total pengguna
 *  - confidence(A→B) = support(A∪B) / support(A)
 *  - lift(A→B)       = confidence(A→B) / support(B)   (> 1 berarti lebih sering bersama daripada kebetulan)
 *
 * Itemset 3 item dipakai sebagai usulan paket bundling untuk admin.
 */
class AssociationMiner
{
    /**
     * @param array<int, string[]> $baskets
     * @return array{n:int, item_counts:array<string,int>, pairs:array, triples:array, rules:array}
     */
    public function mine(array $baskets, int $minCount = 2, float $minConfidence = 0.05): array
    {
        $baskets = array_values(array_filter($baskets, fn ($b) => count($b) > 0));
        $n = count($baskets);

        // L1: item yang cukup sering muncul.
        $itemCounts = [];
        foreach ($baskets as $b) {
            foreach ($b as $item) $itemCounts[$item] = ($itemCounts[$item] ?? 0) + 1;
        }
        $frequent = array_filter($itemCounts, fn ($c) => $c >= $minCount);

        // L2: pasangan dari item yang sering muncul saja (prinsip Apriori: subset dari itemset sering pasti sering).
        $pairCounts = [];
        $prunedBaskets = [];
        foreach ($baskets as $b) {
            $b = array_values(array_filter($b, fn ($i) => isset($frequent[$i])));
            sort($b);
            if (count($b) < 2) continue;
            $prunedBaskets[] = $b;
            $len = count($b);
            for ($i = 0; $i < $len; $i++) {
                for ($j = $i + 1; $j < $len; $j++) {
                    $k = $b[$i] . '|' . $b[$j];
                    $pairCounts[$k] = ($pairCounts[$k] ?? 0) + 1;
                }
            }
        }
        $pairs = array_filter($pairCounts, fn ($c) => $c >= $minCount);

        // L3: kandidat tiga item yang ketiga pasangannya sering (pemangkasan Apriori), lalu dihitung ulang.
        $tripleCounts = [];
        foreach ($prunedBaskets as $b) {
            $len = count($b);
            if ($len < 3 || $len > 40) continue; // batasi agar tidak meledak pada pembeli "borong"
            for ($i = 0; $i < $len; $i++) {
                for ($j = $i + 1; $j < $len; $j++) {
                    if (!isset($pairs[$b[$i] . '|' . $b[$j]])) continue;
                    for ($k = $j + 1; $k < $len; $k++) {
                        if (!isset($pairs[$b[$i] . '|' . $b[$k]], $pairs[$b[$j] . '|' . $b[$k]])) continue;
                        $key = $b[$i] . '|' . $b[$j] . '|' . $b[$k];
                        $tripleCounts[$key] = ($tripleCounts[$key] ?? 0) + 1;
                    }
                }
            }
        }
        $triples = array_filter($tripleCounts, fn ($c) => $c >= $minCount);
        arsort($triples);

        // Aturan dua arah dari setiap pasangan.
        $rules = [];
        foreach ($pairs as $k => $co) {
            [$a, $b] = explode('|', $k);
            foreach ([[$a, $b], [$b, $a]] as [$from, $to]) {
                $confidence = $co / $itemCounts[$from];
                if ($confidence < $minConfidence) continue;
                $lift = $confidence / ($itemCounts[$to] / $n);
                $rules[] = [
                    'from' => $from, 'to' => $to, 'co_count' => $co,
                    'support' => $co / $n, 'confidence' => $confidence, 'lift' => $lift,
                ];
            }
        }
        usort($rules, fn ($x, $y) => [$y['lift'], $y['confidence']] <=> [$x['lift'], $x['confidence']]);

        return ['n' => $n, 'item_counts' => $itemCounts, 'pairs' => $pairs, 'triples' => $triples, 'rules' => $rules];
    }

    /** Hitung ulang dan simpan aturan ke tabel item_associations. */
    public function rebuild(int $minCount = 2, float $minConfidence = 0.05): array
    {
        $result = $this->mine(Catalog::userBaskets(), $minCount, $minConfidence);
        $now = now();

        $rows = array_map(function ($r) use ($now) {
            [$ta, $ia] = explode(':', $r['from']);
            [$tb, $ib] = explode(':', $r['to']);

            return [
                'type_a' => $ta, 'id_a' => (int) $ia, 'type_b' => $tb, 'id_b' => (int) $ib,
                'co_count' => $r['co_count'],
                'support' => round($r['support'], 5),
                'confidence' => round(min($r['confidence'], 1), 4),
                'lift' => round(min($r['lift'], 9999999), 3),
                'computed_at' => $now,
            ];
        }, $result['rules']);

        DB::transaction(function () use ($rows) {
            DB::table('item_associations')->delete();
            foreach (array_chunk($rows, 500) as $chunk) DB::table('item_associations')->insert($chunk);
        });

        return $result;
    }
}
