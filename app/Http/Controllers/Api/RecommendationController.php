<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Recommend\AssociationMiner;
use App\Services\Recommend\Catalog;
use App\Services\Recommend\Popularity;
use App\Services\Recommend\Recommender;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RecommendationController extends Controller
{
    /** GET /recommendations?type=eproduct&id=12 — "Sering dibeli bersama" / bacaan terkait. */
    public function forItem(Request $request, Recommender $recommender)
    {
        $data = $request->validate([
            'type'  => 'required|in:eproduct,course,event,article',
            'id'    => 'required|integer|min:1',
            'limit' => 'nullable|integer|min:1|max:8',
        ]);

        $items = $recommender->forItem(
            $data['type'], (int) $data['id'], $request->user('sanctum')?->id, (int) ($data['limit'] ?? 4)
        );

        return response()->json(['success' => true, 'data' => $items]);
    }

    /** GET /recommendations/cart — saran pelengkap isi keranjang. */
    public function forCart(Request $request, Recommender $recommender)
    {
        $limit = min(8, max(1, (int) $request->query('limit', 4)));

        return response()->json(['success' => true, 'data' => $recommender->forCart($request->user()->id, $limit)]);
    }

    /** GET /trending?type=eproduct — item dengan skor popularitas tertinggi. */
    public function trending(Request $request)
    {
        $type = in_array($request->query('type'), Catalog::TYPES, true) ? $request->query('type') : null;
        $limit = min(12, max(1, (int) $request->query('limit', 6)));
        $items = Catalog::items();

        $out = [];
        foreach (Popularity::map() as $key => $p) {
            $item = $items[$key] ?? null;
            if (!$item || !$item['available'] || ($type && $item['type'] !== $type)) continue;
            $out[] = Catalog::card($item, ['popularity_score' => round($p['score'], 2), 'is_trending' => $p['trending']]);
            if (count($out) >= $limit) break;
        }

        return response()->json(['success' => true, 'data' => $out]);
    }

    // ===================================================================== ADMIN

    /** GET /admin/recommendations — aturan asosiasi, usulan bundling, peringkat popularitas, statistik pengingat. */
    public function adminOverview()
    {
        $items = Catalog::items();
        $mined = Cache::remember('recommend:admin:mined', now()->addMinutes(10), function () {
            return app(AssociationMiner::class)->mine(Catalog::userBaskets(), 2, 0.05);
        });

        $label = fn (string $key) => isset($items[$key])
            ? Catalog::card($items[$key])
            : ['key' => $key, 'title' => '(item tidak tayang)', 'type' => explode(':', $key)[0], 'price' => 0];

        $rules = array_map(fn ($r) => [
            'from' => $label($r['from']), 'to' => $label($r['to']),
            'co_count' => $r['co_count'], 'support' => round($r['support'], 4),
            'confidence' => round($r['confidence'], 3), 'lift' => round($r['lift'], 2),
        ], array_slice($mined['rules'], 0, 40));

        // Usulan paket: itemset 3 item (Apriori), dilengkapi pasangan terkuat bila belum ada.
        $bundles = [];
        foreach (array_slice($mined['triples'], 0, 10, true) as $k => $count) {
            $bundles[] = $this->bundle(explode('|', $k), $count, $mined['n'], $label);
        }
        $pairs = $mined['pairs'];
        arsort($pairs);
        foreach (array_slice($pairs, 0, max(0, 10 - count($bundles)), true) as $k => $count) {
            $bundles[] = $this->bundle(explode('|', $k), $count, $mined['n'], $label);
        }

        $pop = Popularity::map();
        $popularity = [];
        foreach (DB::table('item_popularity')->orderByDesc('score')->limit(60)->get() as $r) {
            $key = Catalog::key($r->type, $r->item_id);
            if (!isset($items[$key])) continue;
            $popularity[] = Catalog::card($items[$key], [
                'score' => round($r->score, 2), 'acquisitions_30d' => $r->acquisitions_30d,
                'views_30d' => $r->views_30d, 'is_trending' => $pop[$key]['trending'] ?? false,
            ]);
        }

        return response()->json(['success' => true, 'data' => [
            'stats' => [
                'buyers' => $mined['n'],
                'multi_item_buyers' => count(array_filter(Catalog::userBaskets(), fn ($b) => count($b) >= 2)),
                'rules' => count($mined['rules']),
                'rules_saved' => DB::table('item_associations')->count(),
                'computed_at' => DB::table('item_associations')->max('computed_at')
                    ?? DB::table('item_popularity')->max('computed_at'),
                'views_30d' => (int) DB::table('content_views')->where('date', '>=', now()->subDays(30)->toDateString())->sum('views'),
                'reminders_30d' => DB::table('course_enrollments')->where('last_reminded_at', '>=', now()->subDays(30))->count(),
                'reminder_opt_out' => DB::table('users')->where('course_reminders_opt_out', true)->count(),
            ],
            'rules' => $rules,
            'bundles' => $bundles,
            'popularity' => $popularity,
        ]]);
    }

    private function bundle(array $keys, int $count, int $n, callable $label): array
    {
        $cards = array_map($label, $keys);
        $total = array_sum(array_map(fn ($c) => (float) ($c['price'] ?? 0), $cards));

        return [
            'items' => $cards,
            'buyers' => $count,
            'support' => $n ? round($count / $n, 4) : 0,
            'total_price' => $total,
            'suggested_price' => (int) (round($total * 0.8 / 1000) * 1000), // usulan diskon paket 20%
        ];
    }

    /** POST /admin/recommendations/rebuild — hitung ulang sekarang. */
    public function adminRebuild()
    {
        Artisan::call('recommend:build');
        Cache::forget('recommend:admin:mined');

        return response()->json(['success' => true, 'message' => trim(Artisan::output())]);
    }
}
