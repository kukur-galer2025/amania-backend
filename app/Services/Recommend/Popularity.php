<?php

namespace App\Services\Recommend;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Skor "Sedang populer" dengan peluruhan waktu eksponensial.
 *
 *   skor = Σ bobot(sinyal) × 0.5^(umur_hari / HALF_LIFE)
 *
 * Pembelian 2 minggu lalu bernilai setengah dari pembelian hari ini, sehingga produk lama yang pernah laris
 * tidak selamanya menutupi produk baru yang sedang naik daun.
 */
class Popularity
{
    public const HALF_LIFE_DAYS = 14;
    private const WINDOW_DAYS = 120;      // sinyal lebih tua dari ini bobotnya < 3%, diabaikan

    private const W_ACQUIRE = 5.0;        // beli / daftar kursus / daftar webinar
    private const W_REVIEW = 3.0;
    private const W_CART = 2.0;
    private const W_VIEW = 0.15;          // per kunjungan halaman detail
    private const W_FRESH = 4.0;          // dorongan awal untuk konten baru (half-life 7 hari)

    /** Catat satu kunjungan halaman detail (abaikan bot; satu hitungan per pengunjung per hari). */
    public static function recordView(string $type, int $id, Request $request): void
    {
        try {
            $ua = strtolower((string) $request->userAgent());
            if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|curl|wget|python|headless/', $ua)) {
                return;
            }
            $visitor = $request->user('sanctum')?->id ?? $request->ip();
            $date = now()->toDateString();
            if (!Cache::add("view:{$type}:{$id}:{$visitor}:{$date}", 1, now()->endOfDay())) return;

            DB::table('content_views')->upsert(
                [['type' => $type, 'item_id' => $id, 'date' => $date, 'views' => 1]],
                ['type', 'item_id', 'date'],
                ['views' => DB::raw('views + 1')]
            );
        } catch (\Throwable $e) {
            Log::debug('Gagal mencatat kunjungan: ' . $e->getMessage()); // tidak boleh mengganggu halaman
        }
    }

    private static function decay(Carbon|string|null $at, Carbon $now, float $halfLife = self::HALF_LIFE_DAYS): float
    {
        if (!$at) return 0.0;
        $age = max(0, Carbon::parse($at)->diffInSeconds($now, false)) / 86400;

        return 0.5 ** ($age / $halfLife);
    }

    /** Hitung ulang skor semua item dan simpan ke tabel item_popularity. */
    public function rebuild(): array
    {
        $now = now();
        $since = $now->copy()->subDays(self::WINDOW_DAYS);
        $since30 = $now->copy()->subDays(30);
        $scores = [];   // key => [score, acq30, views30]

        $bump = function (string $key, float $w, $at, bool $acquisition = false) use (&$scores, $now, $since30) {
            $scores[$key] ??= [0.0, 0, 0];
            $scores[$key][0] += $w * self::decay($at, $now);
            if ($acquisition && Carbon::parse($at)->gte($since30)) $scores[$key][1]++;
        };

        // Pembelian / pendaftaran.
        foreach (DB::table('e_product_order_items as i')->join('e_product_purchases as p', 'p.id', '=', 'i.e_product_purchase_id')
            ->whereIn('p.status', Catalog::PAID)->where('p.created_at', '>=', $since)
            ->get(['i.e_product_id as id', 'p.created_at']) as $r) {
            $bump(Catalog::key('eproduct', $r->id), self::W_ACQUIRE, $r->created_at, true);
        }
        foreach (DB::table('course_enrollments')->whereIn('status', Catalog::PAID)->where('created_at', '>=', $since)
            ->get(['course_id as id', 'created_at']) as $r) {
            $bump(Catalog::key('course', $r->id), self::W_ACQUIRE, $r->created_at, true);
        }
        foreach (DB::table('registrations')->whereIn('status', ['verified', 'pending'])->where('created_at', '>=', $since)
            ->get(['event_id as id', 'created_at']) as $r) {
            $bump(Catalog::key('event', $r->id), self::W_ACQUIRE, $r->created_at, true);
        }

        // Minat: keranjang & ulasan.
        foreach (DB::table('carts')->where('created_at', '>=', $since)->get(['e_product_id as id', 'created_at']) as $r) {
            $bump(Catalog::key('eproduct', $r->id), self::W_CART, $r->created_at);
        }
        foreach (DB::table('e_product_reviews')->where('created_at', '>=', $since)->get(['e_product_id as id', 'rating', 'created_at']) as $r) {
            $bump(Catalog::key('eproduct', $r->id), self::W_REVIEW * ((int) $r->rating / 5), $r->created_at);
        }
        foreach (DB::table('course_reviews')->where('created_at', '>=', $since)->get(['course_id as id', 'rating', 'created_at']) as $r) {
            $bump(Catalog::key('course', $r->id), self::W_REVIEW * ((int) $r->rating / 5), $r->created_at);
        }

        // Kunjungan halaman (per hari).
        foreach (DB::table('content_views')->where('date', '>=', $since->toDateString())->get() as $r) {
            $key = Catalog::key($r->type, $r->item_id);
            $scores[$key] ??= [0.0, 0, 0];
            $scores[$key][0] += self::W_VIEW * $r->views * self::decay($r->date . ' 12:00:00', $now);
            if ($r->date >= $since30->toDateString()) $scores[$key][2] += $r->views;
        }

        // Dorongan konten baru, untuk semua item yang tayang.
        foreach (Catalog::items() as $key => $item) {
            $scores[$key] ??= [0.0, 0, 0];
            $scores[$key][0] += self::W_FRESH * self::decay($item['created_at'], $now, 7);
        }

        $rows = [];
        foreach ($scores as $key => [$score, $acq, $views]) {
            [$type, $id] = explode(':', $key);
            $rows[] = [
                'type' => $type, 'item_id' => (int) $id, 'score' => round($score, 4),
                'acquisitions_30d' => $acq, 'views_30d' => $views, 'computed_at' => $now,
            ];
        }

        DB::transaction(function () use ($rows) {
            DB::table('item_popularity')->delete();
            foreach (array_chunk($rows, 500) as $chunk) DB::table('item_popularity')->insert($chunk);
        });
        Cache::forget('popularity:map:v1');

        return $rows;
    }

    /**
     * Skor per item + penanda "Sedang populer" (3 teratas per tipe dengan aktivitas nyata).
     *
     * @return array<string, array{score: float, trending: bool, rank: int}>
     */
    public static function map(): array
    {
        return Cache::remember('popularity:map:v1', now()->addMinutes(10), function () {
            $out = [];
            $rows = DB::table('item_popularity')->orderByDesc('score')->get();
            $rank = [];
            foreach ($rows as $r) {
                $rank[$r->type] = ($rank[$r->type] ?? 0) + 1;
                $active = $r->acquisitions_30d > 0 || $r->views_30d >= 15;
                $out[Catalog::key($r->type, $r->item_id)] = [
                    'score' => (float) $r->score,
                    'rank' => $rank[$r->type],
                    'trending' => $active && $rank[$r->type] <= 3 && $r->score >= 3,
                ];
            }

            return $out;
        });
    }

    /** Tempelkan popularity_score & is_trending ke koleksi model (untuk endpoint daftar). */
    public static function attach(iterable $models, string $type): void
    {
        $map = self::map();
        foreach ($models as $m) {
            $p = $map[Catalog::key($type, $m->id)] ?? null;
            $m->popularity_score = $p ? round($p['score'], 2) : 0;
            $m->is_trending = $p['trending'] ?? false;
        }
    }
}
