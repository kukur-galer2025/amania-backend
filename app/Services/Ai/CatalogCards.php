<?php

namespace App\Services\Ai;

use App\Models\Course;
use App\Models\EProduct;
use App\Models\Event;

/**
 * Kartu katalog bergambar untuk jawaban chatbot.
 *
 * Jawaban LLM (Tingkat B/C) hanya berupa teks; kelas ini membaca tautan katalog yang disebut di jawaban
 * (/e-products/{slug}, /courses/{slug}, /events/{slug}) lalu menyusun kartu dari DATA ASLI basis data,
 * sehingga gambar, judul, dan harga pada kartu tidak pernah dikarang model. Hanya item yang terbit yang dibuatkan kartu.
 */
class CatalogCards
{
    public const MAX_CARDS = 3;

    /** Penanda kartu yang dibaca widget (format sama dengan kartu Tingkat A). */
    public static function marker(array $card): string
    {
        return '[CARD:' . json_encode($card, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "]\n";
    }

    /** Path gambar relatif di storage publik; selain itu (URL penuh, "..", karakter aneh) dibuang. */
    public static function image(?string $path): ?string
    {
        $path = ltrim(trim((string) $path), '/');
        if ($path === '' || str_contains($path, '..') || !preg_match('#^[A-Za-z0-9/_.\-]+$#', $path)) {
            return null;
        }

        return mb_substr($path, 0, 300);
    }

    public static function rupiah(int|float $n): string
    {
        return $n == 0 ? 'GRATIS' : 'Rp ' . number_format($n, 0, ',', '.');
    }

    /**
     * Kartu untuk item katalog yang ditautkan pada jawaban, urut sesuai kemunculan, tanpa duplikat.
     *
     * @return array<int, array<string, mixed>>
     */
    public function forAnswer(string $answer, int $max = self::MAX_CARDS): array
    {
        // Gaya tulisan model tidak konsisten: kadang [Judul](/e-products/slug), kadang "[/e-products/slug]", path
        // polos, atau hanya judul tebal tanpa tautan. Semua bentuk itu dikenali; urutan kartu = urutan kemunculan.
        $refs = []; // offset => [type, slug]
        if (preg_match_all('#(?<![\w.\-/])/(e-products|courses|events)/([A-Za-z0-9\-]{1,200})#', $answer, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $x) {
                $refs[$x[0][1]] = [$x[1][0], $x[2][0]];
            }
        }
        if (preg_match_all('#\*\*([^*\n]{3,200})\*\*#u', $answer, $b, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($b as $x) {
                if ($hit = $this->titleMatch($x[1][0])) {
                    $refs[$x[0][1]] ??= $hit;
                }
            }
        }
        if (!$refs) {
            return [];
        }
        ksort($refs);

        $wanted = [];
        foreach ($refs as [$type, $slug]) {
            $wanted["{$type}:{$slug}"] ??= [$type, $slug];
        }
        $wanted = array_slice(array_values($wanted), 0, $max);

        $slugs = fn (string $t) => array_values(array_map(fn ($w) => $w[1], array_filter($wanted, fn ($w) => $w[0] === $t)));
        $found = [];
        if ($s = $slugs('e-products')) {
            foreach (EProduct::where('is_published', true)->whereIn('slug', $s)->with('category')->get() as $p) {
                $found["e-products:{$p->slug}"] = $this->eproduct($p);
            }
        }
        if ($s = $slugs('courses')) {
            foreach (Course::where('is_published', true)->whereIn('slug', $s)->with('category')->get() as $c) {
                $found["courses:{$c->slug}"] = $this->course($c);
            }
        }
        if ($s = $slugs('events')) {
            foreach (Event::whereIn('slug', $s)->get() as $e) {
                $found["events:{$e->slug}"] = $this->event($e);
            }
        }

        $cards = [];
        foreach ($wanted as [$type, $slug]) {
            if (isset($found["{$type}:{$slug}"])) {
                $cards[] = $found["{$type}:{$slug}"];
            }
        }

        return $cards;
    }

    private ?array $titleIndex = null;

    private static function norm(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(strip_tags($s)))));
    }

    /**
     * Judul tebal pada jawaban → e-product/kursus TERBIT dengan judul tersebut. Cocok bila sama persis, atau
     * (minimal 2 kata & 8 huruf) merupakan bagian dari tepat SATU judul, mis. "Audit Sistem Informasi" →
     * "E-Book: Audit Sistem Informasi". Ambigu = tidak dibuatkan kartu.
     */
    private function titleMatch(string $bold): ?array
    {
        $q = self::norm($bold);
        if ($q === '') {
            return null;
        }

        $this->titleIndex ??= array_merge(
            EProduct::where('is_published', true)->get(['title', 'slug'])
                ->map(fn ($p) => [self::norm($p->title), 'e-products', $p->slug])->all(),
            Course::where('is_published', true)->get(['title', 'slug'])
                ->map(fn ($c) => [self::norm($c->title), 'courses', $c->slug])->all(),
        );

        foreach ($this->titleIndex as [$t, $type, $slug]) {
            if ($t === $q) {
                return [$type, $slug];
            }
        }
        if (mb_strlen($q) < 8 || substr_count($q, ' ') < 1) {
            return null;
        }
        $hits = array_values(array_filter($this->titleIndex, fn ($i) => str_contains(' ' . $i[0] . ' ', ' ' . $q . ' ')));

        return count($hits) === 1 ? [$hits[0][1], $hits[0][2]] : null;
    }

    public function eproduct(EProduct $p): array
    {
        return [
            'type' => 'eproduct', 'title' => $p->title, 'subtitle' => 'Kategori: ' . ($p->category?->name ?? 'Modul Digital'),
            'badge' => ['label' => self::rupiah((int) $p->price), 'color' => 'violet'], 'detail' => 'Akses Selamanya',
            'link' => "/e-products/{$p->slug}", 'icon' => 'package', 'variant' => 'catalog', 'image' => self::image($p->cover_image),
        ];
    }

    public function course(Course $c): array
    {
        $lvl = ucfirst((string) ($c->level ?: 'Semua level'));

        return [
            'type' => 'course', 'title' => $c->title, 'subtitle' => "Level: {$lvl} | " . ($c->category?->name ?? 'Umum'),
            'badge' => ['label' => self::rupiah((int) $c->price), 'color' => 'green'], 'detail' => 'Bersertifikat Resmi',
            'link' => "/courses/{$c->slug}", 'icon' => 'course', 'variant' => 'catalog', 'image' => self::image($c->thumbnail),
        ];
    }

    public function event(Event $e): array
    {
        $when = $e->start_time ? EventSchedule::format($e->start_time) . ' WIB' : 'Jadwal menyusul';

        return [
            'type' => 'event', 'title' => $e->title, 'subtitle' => $when,
            'badge' => ['label' => self::rupiah((int) $e->basic_price), 'color' => 'blue'], 'detail' => $e->venue ?: 'Online',
            'link' => "/events/{$e->slug}", 'icon' => 'calendar', 'variant' => 'catalog', 'image' => self::image($e->image),
        ];
    }
}
