<?php

namespace App\Services\Recommend;

use App\Support\TextNormalizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Satu pintu data katalog (e-produk, kursus, event, artikel) dan "keranjang" kepemilikan tiap pengguna.
 * Dipakai bersama oleh Apriori, skor popularitas, rekomendasi, dan pencarian.
 *
 * Kunci item berbentuk "tipe:id", mis. "eproduct:12".
 */
class Catalog
{
    public const TYPES = ['eproduct', 'course', 'event', 'article'];

    /** Status transaksi yang dianggap lunas (sama seperti di controller). */
    public const PAID = ['PAID', 'success', 'SETTLED'];
    public const REG_OK = ['verified'];

    public const TYPE_LABEL = [
        'eproduct' => 'E-Produk',
        'course'   => 'Kursus',
        'event'    => 'Webinar',
        'article'  => 'Artikel',
    ];

    public static function key(string $type, int|string $id): string
    {
        return $type . ':' . (int) $id;
    }

    public static function forget(): void
    {
        Cache::forget('catalog:items:v1');
    }

    /**
     * Semua item yang sedang tayang, dinormalisasi. Disimpan sebentar di cache agar halaman detail tetap cepat.
     *
     * @return array<string, array> kunci "tipe:id"
     */
    public static function items(): array
    {
        return Cache::remember('catalog:items:v1', now()->addMinutes(5), function () {
            $items = [];
            $now = Carbon::now();

            $products = DB::table('e_products as p')
                ->leftJoin('e_product_categories as c', 'c.id', '=', 'p.e_product_category_id')
                ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
                ->where('p.is_published', true)
                ->get(['p.id', 'p.title', 'p.slug', 'p.description', 'p.price', 'p.cover_image', 'p.created_at',
                    'p.e_product_category_id as category_id', 'c.name as category', 'u.name as author']);
            foreach ($products as $p) {
                $items[self::key('eproduct', $p->id)] = self::row('eproduct', $p, [
                    'image' => $p->cover_image,
                    'link'  => "/e-products/{$p->slug}",
                    'body'  => $p->description,
                ]);
            }

            $courses = DB::table('courses as k')
                ->leftJoin('course_categories as c', 'c.id', '=', 'k.course_category_id')
                ->leftJoin('users as u', 'u.id', '=', 'k.user_id')
                ->where('k.is_published', true)
                ->get(['k.id', 'k.title', 'k.slug', 'k.description', 'k.price', 'k.thumbnail', 'k.level', 'k.created_at',
                    'k.course_category_id as category_id', 'c.name as category', 'u.name as author']);
            foreach ($courses as $k) {
                $items[self::key('course', $k->id)] = self::row('course', $k, [
                    'image' => $k->thumbnail,
                    'link'  => "/courses/{$k->slug}",
                    'body'  => $k->description,
                    'level' => $k->level,
                ]);
            }

            $events = DB::table('events as e')
                ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
                ->get(['e.id', 'e.title', 'e.slug', 'e.description', 'e.basic_price as price', 'e.premium_price',
                    'e.image', 'e.start_time', 'e.end_time', 'e.venue', 'e.created_at', 'u.name as author']);
            foreach ($events as $e) {
                $start = $e->start_time ? Carbon::parse($e->start_time) : null;
                $end = $e->end_time ? Carbon::parse($e->end_time) : ($start?->copy()->addHours(2));
                $items[self::key('event', $e->id)] = self::row('event', $e, [
                    'image'      => $e->image,
                    'link'       => "/events/{$e->slug}",
                    'body'       => $e->description,
                    'start_time' => $e->start_time,
                    'venue'      => $e->venue,
                    'premium_price' => (float) ($e->premium_price ?? 0),
                    // Event yang sudah lewat tetap bisa dicari, tetapi tidak direkomendasikan.
                    'available'  => $end ? $end->gte($now) : true,
                ]);
            }

            $articles = DB::table('articles as a')
                ->leftJoin('article_categories as c', 'c.id', '=', 'a.article_category_id')
                ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->where('a.is_published', 1)
                ->get(['a.id', 'a.title', 'a.slug', 'a.content', 'a.image', 'a.tags', 'a.read_time', 'a.created_at',
                    'a.article_category_id as category_id', 'c.name as category', 'u.name as author']);
            foreach ($articles as $a) {
                $tags = json_decode((string) $a->tags, true);
                $tags = is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [];
                $items[self::key('article', $a->id)] = self::row('article', $a, [
                    'image'     => $a->image,
                    'link'      => "/articles/{$a->slug}",
                    'body'      => $a->content,
                    'tags'      => $tags,
                    'read_time' => $a->read_time,
                    'price'     => 0,
                ]);
            }

            return $items;
        });
    }

    private static function row(string $type, object $r, array $extra): array
    {
        $body = $extra['body'] ?? '';
        unset($extra['body']);
        $tags = $extra['tags'] ?? [];

        return array_merge([
            'key'         => self::key($type, $r->id),
            'type'        => $type,
            'type_label'  => self::TYPE_LABEL[$type],
            'id'          => (int) $r->id,
            'title'       => (string) $r->title,
            'slug'        => (string) $r->slug,
            'price'       => (float) ($r->price ?? 0),
            'category'    => $r->category ?? null,
            'category_id' => isset($r->category_id) ? (int) $r->category_id : null,
            'author'      => $r->author ?? null,
            'created_at'  => $r->created_at,
            'available'   => true,
            'tags'        => [],
            // Bahan kemiripan & pencarian (tidak dikirim ke browser).
            'title_tokens' => TextNormalizer::tokens($r->title),
            'meta_tokens'  => TextNormalizer::tokens(trim(($r->category ?? '') . ' ' . implode(' ', $tags))),
            'body_tokens'  => array_slice(TextNormalizer::tokens(mb_substr(strip_tags((string) $body), 0, 600)), 0, 60),
            'author_tokens' => TextNormalizer::tokens($r->author ?? ''),
        ], $extra);
    }

    /** Bentuk ringkas untuk dikirim ke frontend. */
    public static function card(array $item, array $extra = []): array
    {
        return array_merge(array_intersect_key($item, array_flip([
            'key', 'type', 'type_label', 'id', 'title', 'slug', 'link', 'image', 'price', 'premium_price',
            'category', 'author', 'start_time', 'venue', 'level', 'read_time', 'available',
        ])), $extra);
    }

    /**
     * Keranjang kepemilikan per pengguna: semua e-produk yang lunas, kursus yang diikuti, dan webinar yang diikuti.
     * Satu pengguna = satu transaksi bagi Apriori, sehingga pembelian di waktu berbeda tetap saling terhubung.
     *
     * @return array<int, string[]> user_id => daftar kunci item
     */
    public static function userBaskets(?int $onlyUser = null): array
    {
        $baskets = [];
        $add = function ($rows, string $type) use (&$baskets) {
            foreach ($rows as $r) {
                $baskets[(int) $r->user_id][self::key($type, $r->item_id)] = true;
            }
        };

        $add(DB::table('e_product_order_items as i')
            ->join('e_product_purchases as p', 'p.id', '=', 'i.e_product_purchase_id')
            ->whereIn('p.status', self::PAID)
            ->when($onlyUser, fn ($q) => $q->where('p.user_id', $onlyUser))
            ->get(['p.user_id', 'i.e_product_id as item_id']), 'eproduct');

        $add(DB::table('course_enrollments')
            ->whereIn('status', self::PAID)
            ->when($onlyUser, fn ($q) => $q->where('user_id', $onlyUser))
            ->get(['user_id', 'course_id as item_id']), 'course');

        $add(DB::table('registrations')
            ->whereIn('status', self::REG_OK)
            ->whereNotNull('user_id')
            ->when($onlyUser, fn ($q) => $q->where('user_id', $onlyUser))
            ->get(['user_id', 'event_id as item_id']), 'event');

        return array_map('array_keys', $baskets);
    }

    /** Kunci item yang sudah dimiliki pengguna (agar tidak direkomendasikan lagi). */
    public static function ownedBy(?int $userId): array
    {
        if (!$userId) return [];

        return self::userBaskets($userId)[$userId] ?? [];
    }
}
