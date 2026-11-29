<?php

namespace App\Services\Ai;

use App\Models\Course;
use App\Models\EProduct;
use App\Models\Event;
use App\Models\Registration;
use App\Models\AiKnowledgeItem;

/**
 * Retrieval pengetahuan: katalog event/e-product/kursus (cache + top-k) dan basis pengetahuan FAQ/kebijakan.
 */
class KnowledgeBase
{
    /** Jumlah dokumen relevan (top-k) pada retrieval terakhir; dipakai untuk log. */
    public int $lastRagDocs = 0;

    public function __construct(private AssistantSettings $settings, private PromptGuard $guard)
    {
    }

    // ─────────────────────────────────────────────────────────
    // JALUR 1: MULTI-DOMAIN KNOWLEDGE RAG CONTEXT
    //
    // Retrieval:
    //  1. Katalog statis (event/e-product/kursus) di-cache {CATALOG_TTL} detik agar DB tidak di-query tiap pesan.
    //  2. Data yang berubah cepat (sisa kuota, status "akan datang") SELALU dihitung live.
    //  3. Semua item tampil sebagai indeks ringkas (1 baris) supaya model tahu seluruh isi katalog,
    //     sedangkan deskripsi panjang hanya disertakan untuk top-k dokumen yang paling relevan dengan pertanyaan.
    // ─────────────────────────────────────────────────────────
    private const CATALOG_CACHE_KEY = 'ai_assistant:catalog:v6';
    private const CATALOG_TTL       = 300; // detik
    private const RETRIEVAL_TOP_K   = 5;
    private const INDEX_MAX_PER_TYPE = 40;
    private const MAX_ACTIVE_EVENTS  = 100; // event akan datang/berlangsung yang dimuat
    private const MAX_FINISHED_LOADED = 5;   // riwayat event selesai yang dimuat (sisanya hanya dihitung)

    /** Hapus cache katalog (panggil dari admin saat event/produk/kursus berubah bila perlu). */
    public static function flushCatalogCache(): void
    {
        \Illuminate\Support\Facades\Cache::forget(self::CATALOG_CACHE_KEY);
    }

    /**
     * Katalog statis (tanpa data yang cepat berubah), siap di-cache.
     */
    private function loadCatalog(): array
    {
        return \Illuminate\Support\Facades\Cache::remember(self::CATALOG_CACHE_KEY, self::CATALOG_TTL, function () {
            // Hanya event yang masih relevan yang dimuat, BUKAN semua event sepanjang masa: yang akan datang/berlangsung
            // ditambah beberapa yang terakhir selesai sebagai riwayat; jumlah event selesai dihitung terpisah.
            // (Sebelumnya semua event dimuat urut dari yang tertua lalu dipotong 40 pertama, sehingga webinar baru
            // terpotong begitu total event melebihi 40.)
            $cutoff = now();
            $activeEvents = Event::where(fn ($q) => $q->where('end_time', '>=', $cutoff)->orWhereNull('end_time'))
                ->orderBy('start_time', 'asc')->limit(self::MAX_ACTIVE_EVENTS)->get();
            $recentFinished = Event::where('end_time', '<', $cutoff)->orderByDesc('end_time')->limit(self::MAX_FINISHED_LOADED)->get();
            $eventsFinishedTotal = Event::where('end_time', '<', $cutoff)->count();

            $events = $activeEvents->concat($recentFinished)->map(fn ($e) => [
                'id'            => $e->id,
                'title'         => $this->guard->sanitize($e->title),
                'link'          => '/events/' . $e->slug,
                'start'         => $e->start_time ? $e->start_time->toIso8601String() : null,
                'end'           => $e->end_time ? $e->end_time->toIso8601String() : null,
                'venue'         => $this->guard->sanitize($e->venue ?: 'Online via Zoom/Meet'),
                'basic_price'   => (int) $e->basic_price,
                'premium_price' => (int) ($e->premium_price ?? 0),
                'quota'         => $e->quota,
                'description'   => $this->guard->sanitize(strip_tags((string) $e->description), 300),
            ])->all();

            $eproducts = EProduct::where('is_published', true)->with('category')->get()->map(fn ($p) => [
                'id'          => $p->id,
                'title'       => $this->guard->sanitize($p->title),
                'link'        => '/e-products/' . $p->slug,
                'category'    => $this->guard->sanitize($p->category?->name ?? 'Modul Digital', 60),
                'price'       => (int) $p->price,
                'description' => $this->guard->sanitize(strip_tags((string) $p->description), 300),
            ])->all();

            $courses = Course::where('is_published', true)->with('category')->get()->map(fn ($c) => [
                'id'          => $c->id,
                'title'       => $this->guard->sanitize($c->title),
                'link'        => '/courses/' . $c->slug,
                'category'    => $this->guard->sanitize($c->category?->name ?? 'Pelatihan', 60),
                'level'       => $this->guard->sanitize(ucfirst($c->level ?? 'Semua'), 30),
                'price'       => (int) $c->price,
                'description' => $this->guard->sanitize(strip_tags((string) $c->description), 300),
            ])->all();

            // Basis pengetahuan (FAQ/kebijakan) dari admin. Jika tabel belum ada, abaikan (pakai info bawaan).
            try {
                $knowledge = \App\Models\AiKnowledgeItem::where('is_active', true)->get()->map(fn ($k) => [
                    'id'       => $k->id,
                    'title'    => (string) $k->title,
                    'category' => (string) $k->category,
                    'content'  => (string) $k->content,
                    'keywords' => (string) $k->keywords,
                    'pinned'   => (bool) $k->is_pinned,
                ])->all();
            } catch (\Throwable $e) {
                $knowledge = [];
            }

            return compact('events', 'eproducts', 'courses', 'knowledge', 'eventsFinishedTotal');
        });
    }

    /**
     * Pecah query menjadi token pencarian (huruf kecil, tanpa stopword umum).
     */
    public function tokenize(string $text): array
    {
        static $stop = [
            'yang','dan','atau','untuk','dengan','dari','dalam','pada','saya','kamu','anda','apa','apakah','bagaimana',
            'berapa','kapan','dimana','mana','ada','adalah','itu','ini','akan','bisa','tolong','mau','ingin','tentang',
            'seperti','sudah','belum','tidak','lagi','juga','ke','di','nya','sih','dong','ya','the','and','for',
        ];
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $words,
            fn ($w) => mb_strlen($w) >= 3 && !in_array($w, $stop, true)
        )));
    }

    /**
     * Skor relevansi dokumen terhadap token query: judul bobot 3, kategori 2, deskripsi 1.
     */
    private function scoreDoc(array $doc, array $tokens): int
    {
        if (!$tokens) {
            return 0;
        }
        $title = mb_strtolower($doc['title'] ?? '');
        $cat   = mb_strtolower($doc['category'] ?? '');
        $desc  = mb_strtolower($doc['description'] ?? '');

        $score = 0;
        foreach ($tokens as $t) {
            if (str_contains($title, $t)) $score += 3;
            if ($cat !== '' && str_contains($cat, $t)) $score += 2;
            if ($desc !== '' && str_contains($desc, $t)) $score += 1;
        }

        return $score;
    }

    /**
     * Cari entri FAQ/kebijakan yang cocok PERSIS dengan pertanyaan (untuk dijawab tanpa LLM).
     * Konservatif: butuh >= 2 kata bermakna, sebagian besar kata harus ada di judul/kata kunci entri,
     * dan satu entri harus jelas unggul dari entri lain. Ragu → null (naik ke LLM).
     *
     * @return array{title:string, content:string, coverage:float}|null
     */
    public function matchFaq(string $query): ?array
    {
        try {
            $kb = $this->loadCatalog()['knowledge'] ?? [];
        } catch (\Throwable $e) {
            return null;
        }
        $tokens = $this->tokenize($query);
        if (count($tokens) < 2 || !$kb) {
            return null;
        }

        $scored = [];
        foreach ($kb as $item) {
            $hay = mb_strtolower($item['title'] . ' ' . $item['keywords']);
            $hit = 0;
            foreach ($tokens as $t) {
                if (str_contains($hay, $t)) {
                    $hit++;
                }
            }
            $scored[] = ['coverage' => $hit / count($tokens), 'item' => $item];
        }
        usort($scored, fn ($a, $b) => $b['coverage'] <=> $a['coverage']);

        $best = $scored[0];
        $second = $scored[1]['coverage'] ?? 0.0;
        if ($best['coverage'] < 0.75 || $best['coverage'] - $second < 0.2) {
            return null;
        }

        return [
            'title'    => (string) $best['item']['title'],
            'content'  => (string) $best['item']['content'],
            'coverage' => round($best['coverage'], 3),
        ];
    }

    /**
     * Konteks KECIL untuk tingkat B: hanya bagian domain yang relevan (+ kebijakan/CS), tanpa pilar lain.
     * Data kuota/status tetap dihitung live oleh buildContext().
     */
    public function domainContext(string $domain, string $query = ''): string
    {
        $full = $this->buildContext($query);
        $sections = preg_split('/(?==== )/', $full, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $want = match ($domain) {
            'event'    => ['PILAR 1'],
            'eproduct' => ['PILAR 2'],
            'course'   => ['PILAR 3'],
            default    => [],
        };
        $want[] = 'KEBIJAKAN';

        $keep = [];
        foreach ($sections as $sec) {
            $head = strtok($sec, "\n");
            foreach ($want as $marker) {
                if (str_starts_with($sec, '=== ') && str_contains((string) $head, $marker)) {
                    $keep[] = $sec;
                    break;
                }
            }
        }

        return $keep ? implode('', $keep) : $full; // gagal memilah → konteks penuh (aman)
    }

    // ─────────────────────────────────────────────────────────
    // RETRIEVAL HIBRIDA: kata kunci berbobot + semantik (embedding), digabung dengan Reciprocal Rank Fusion
    // ─────────────────────────────────────────────────────────
    private const RRF_K = 60;

    private function semanticEnabled(): bool
    {
        return !empty($this->settings->all()['semantic_retrieval']);
    }

    /** Hasil pencarian semantik, atau [] bila dimatikan / indeks kosong / API gagal (retrieval tetap berjalan dengan kata kunci). */
    private function semanticHits(string $query): array
    {
        if (!$this->semanticEnabled() || trim($query) === '') {
            return [];
        }
        try {
            return app(SemanticRetriever::class)->search($query, 10);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Pencarian semantik gagal, memakai kata kunci: ' . $e->getMessage());

            return [];
        }
    }

    /** Kunci dokumen = "<jenis>:<indeks di katalog>", terurut dari skor kata kunci tertinggi (skor > 0). */
    private function keywordRanking(array $catalog, array $tokens, array $types): array
    {
        $scored = [];
        foreach ($types as $type) {
            foreach ($catalog[$type] ?? [] as $i => $doc) {
                $s = $type === 'knowledge'
                    ? $this->scoreDoc(['title' => $doc['title'], 'category' => $doc['category'] . ' ' . $doc['keywords'], 'description' => $doc['content']], $tokens)
                    : $this->scoreDoc($doc, $tokens);
                if ($s > 0) {
                    $scored[] = ['key' => "{$type}:{$i}", 'score' => $s];
                }
            }
        }
        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_column($scored, 'key');
    }

    /** Kunci dokumen dari hasil semantik (id basis data → indeks katalog), terurut dari paling mirip. */
    private function semanticRanking(array $catalog, array $hits, array $types): array
    {
        static $map = ['event' => 'events', 'eproduct' => 'eproducts', 'course' => 'courses', 'knowledge' => 'knowledge'];
        $keys = [];
        foreach ($hits as $h) {
            $type = $map[$h['type']] ?? null;
            if (!$type || !in_array($type, $types, true)) {
                continue;
            }
            foreach ($catalog[$type] ?? [] as $i => $doc) {
                if ((int) ($doc['id'] ?? -1) === (int) $h['id']) {
                    $keys[] = "{$type}:{$i}";
                    break;
                }
            }
        }

        return $keys;
    }

    /**
     * Reciprocal Rank Fusion: skor(d) = Σ 1/(k + peringkat). Dokumen yang muncul di kedua daftar naik;
     * dokumen yang hanya ditemukan satu cara tetap ikut. Hasil: kunci => skor, terurut turun.
     *
     * @return array<string, float>
     */
    private function fuse(array ...$rankings): array
    {
        $scores = [];
        foreach ($rankings as $ranking) {
            foreach (array_values($ranking) as $rank => $key) {
                $scores[$key] = ($scores[$key] ?? 0.0) + 1.0 / (self::RRF_K + $rank + 1);
            }
        }
        arsort($scores);

        return $scores;
    }

    /**
     * Peringkat dokumen untuk evaluasi retrieval (tanpa membangun konteks).
     *
     * @param  string  $mode  keyword | semantic | hybrid
     * @return array<int, array{type:string, id:int, title:string}> terurut paling relevan
     */
    public function rankDocuments(string $query, string $mode = 'hybrid', int $limit = 10): array
    {
        $catalog = $this->loadCatalog();
        $types = ['events', 'eproducts', 'courses', 'knowledge'];
        $kw = $mode === 'semantic' ? [] : $this->keywordRanking($catalog, $this->tokenize($query), $types);
        $sem = $mode === 'keyword' ? [] : $this->semanticRanking($catalog, app(SemanticRetriever::class)->search($query, 10), $types);
        $ids = ['events' => 'event', 'eproducts' => 'eproduct', 'courses' => 'course', 'knowledge' => 'knowledge'];

        $out = [];
        foreach (array_slice(array_keys($this->fuse($kw, $sem)), 0, $limit) as $key) {
            [$type, $i] = explode(':', $key);
            $doc = $catalog[$type][(int) $i];
            $out[] = ['type' => $ids[$type], 'id' => (int) ($doc['id'] ?? 0), 'title' => (string) $doc['title']];
        }

        return $out;
    }

    public function buildContext(string $query = ''): string
    {
        $ctx = "=== PROFIL PLATFORM LAYANAN DIGITAL TERPADU AMANIA ===\n";
        $ctx .= "Amania adalah platform edukasi & ekosistem layanan digital terpadu yang menyatukan 3 pilar layanan:\n";
        $ctx .= "1. Penyelenggaraan Webinar & Seminar Daring (Events)\n";
        $ctx .= "2. Modul Komersial E-Products Premium (E-Books, Templates, Assets)\n";
        $ctx .= "3. Kelas Pelatihan Kursus Online Bersertifikat (Courses & LMS)\n";
        $ctx .= "Platform ini dilengkapi dengan gateway pembayaran multi-metode (QRIS Dinamis & Transfer Bank Manual) dan sistem akun tunggal terintegrasi.\n\n";

        $catalog = $this->loadCatalog();
        $tokens  = $this->tokenize($query);
        $rupiah  = fn (int $n) => $n === 0 ? 'GRATIS' : 'Rp ' . number_format($n, 0, ',', '.');

        // Pilih top-k lintas jenis dokumen katalog: kata kunci berbobot DIGABUNG dengan pencarian semantik (embedding)
        // memakai Reciprocal Rank Fusion. Tanpa indeks/embedding, hasilnya identik dengan retrieval kata kunci murni.
        $semantic = $this->semanticHits($query);
        $relevant = array_slice($this->fuse(
            $this->keywordRanking($catalog, $tokens, ['events', 'eproducts', 'courses']),
            $this->semanticRanking($catalog, $semantic, ['events', 'eproducts', 'courses'])
        ), 0, self::RETRIEVAL_TOP_K, true);
        $this->lastRagDocs = count($relevant);
        $docScore = fn (string $type, int $i) => $relevant[$type . ':' . $i] ?? 0;

        // Urutkan indeks: dokumen relevan dulu, lalu urutan asli; batasi jumlah per jenis.
        $order = function (string $type) use ($catalog, $docScore) {
            $idx = array_keys($catalog[$type]);
            usort($idx, fn ($a, $b) => $docScore($type, $b) <=> $docScore($type, $a) ?: $a <=> $b);
            return array_slice($idx, 0, self::INDEX_MAX_PER_TYPE);
        };

        // 1. Event — status (akan datang / berlangsung / selesai) & sisa kuota dihitung LIVE terhadap waktu SEKARANG.
        //    Webinar yang sudah selesai dipisah tegas dan TIDAK disertai kuota/harga, agar model tidak menawarkannya.
        if ($catalog['events']) {
            $now = now();
            $available = []; // akan datang + sedang berlangsung
            $finished  = [];

            // Urutan event: yang relevan dengan pertanyaan dulu, lalu urutan jadwal. TANPA dipotong di sini:
            // pemotongan dilakukan SETELAH dipisah antara tersedia dan selesai.
            $eventIdx = array_keys($catalog['events']);
            usort($eventIdx, fn ($a, $b) => $docScore('events', $b) <=> $docScore('events', $a) ?: $a <=> $b);

            foreach ($eventIdx as $i) {
                $e = $catalog['events'][$i];
                $start = $e['start'] ? \Illuminate\Support\Carbon::parse($e['start']) : null;
                $end   = $e['end'] ? \Illuminate\Support\Carbon::parse($e['end']) : null;
                $status = EventSchedule::status($start, $end, $now);

                if ($status === EventSchedule::FINISHED) {
                    $finished[] = ['e' => $e, 'start' => $start, 'end' => $end ?? $start->copy()->addHours(3)];
                } else {
                    $available[] = ['i' => $i, 'e' => $e, 'start' => $start, 'end' => $end, 'status' => $status];
                }
            }

            $availableTotal = count($available);
            $available = array_slice($available, 0, self::INDEX_MAX_PER_TYPE);

            // Kuota hanya relevan untuk webinar yang masih tersedia (1 query)
            $registered = $available
                ? Registration::whereIn('event_id', array_column(array_column($available, 'e'), 'id'))
                    ->whereIn('status', ['verified', 'pending'])
                    ->selectRaw('event_id, COUNT(*) as total')
                    ->groupBy('event_id')
                    ->pluck('total', 'event_id')
                : collect();

            $ctx .= "=== PILAR 1: KATALOG WEBINAR & SEMINAR DARING ===\n";
            $ctx .= 'WAKTU SEKARANG: ' . $now->copy()->locale('id')->translatedFormat('l, d F Y, H:i') . " WIB\n";
            $finishedTotal = max((int) ($catalog['eventsFinishedTotal'] ?? 0), count($finished));
            $ctx .= 'RINGKASAN: ' . $availableTotal . ' webinar masih tersedia (akan datang/sedang berlangsung), '
                . $finishedTotal . " sudah selesai.\n";

            if (!$available) {
                $ctx .= "PENTING: SAAT INI TIDAK ADA webinar yang akan datang maupun sedang berlangsung. Semua webinar yang ada sudah SELESAI "
                    . "dan pendaftarannya DITUTUP. JANGAN menawarkan pendaftaran dan JANGAN menyebut sisa kuota. Jawab dengan jujur bahwa "
                    . "belum ada jadwal webinar baru, lalu arahkan pengguna ke kursus/e-product atau minta memantau halaman /events.\n";
            } else {
                $ctx .= "--- WEBINAR TERSEDIA (boleh ditawarkan & didaftar) ---\n";
                foreach ($available as $a) {
                    $e = $a['e'];
                    $ctx .= "- Judul: {$e['title']}\n";
                    $ctx .= "  Link: {$e['link']}\n";
                    $ctx .= '  Status: ' . EventSchedule::label($a['status']) . "\n";
                    $ctx .= '  Waktu: ' . ($a['start'] ? EventSchedule::format($a['start']) . ' WIB' : 'TBA')
                        . ($a['end'] ? ' s.d. ' . EventSchedule::format($a['end']) . ' WIB' : '') . "\n";
                    $ctx .= "  Venue: {$e['venue']}\n";
                    $ctx .= '  Harga Tiket: ' . $rupiah($e['basic_price']) . ' (Premium: Rp ' . number_format($e['premium_price'], 0, ',', '.') . ")\n";
                    $ctx .= '  Sisa Kuota Kursi Realtime: ' . EventSchedule::quotaText($e['quota'] === null ? null : (int) $e['quota'], (int) ($registered[$e['id']] ?? 0)) . "\n";
                    if ($e['description'] !== '' && $docScore('events', $a['i']) > 0) {
                        $ctx .= "  Deskripsi: {$e['description']}\n";
                    }
                }
            }

            if ($availableTotal > count($available)) {
                $ctx .= '- … dan ' . ($availableTotal - count($available)) . " webinar tersedia lainnya (lihat /events)\n";
            }

            if ($finished) {
                // Terbaru dulu, dibatasi agar prompt tetap ringkas
                usort($finished, fn ($x, $y) => $y['end'] <=> $x['end']);
                $ctx .= "--- WEBINAR SUDAH SELESAI (hanya riwayat; TIDAK bisa didaftar; jangan sebut kuota/harga) ---\n";
                foreach (array_slice($finished, 0, 5) as $f) {
                    // Waktu & venue tetap disertakan: pengguna sering menanyakan riwayat (sertifikat, rekaman, dsb.)
                    $mulai = $f['start'] ? '; dimulai ' . EventSchedule::format($f['start']) . ' WIB' : '';
                    $ctx .= "- {$f['e']['title']} (selesai " . EventSchedule::format($f['end'], false)
                        . "{$mulai}; venue: {$f['e']['venue']})\n";
                }
                $hidden = $finishedTotal - min(5, count($finished));
                if ($hidden > 0) {
                    $ctx .= '- … dan ' . $hidden . " webinar selesai lainnya\n";
                }
            }
            $ctx .= "\n";
        }

        // 2. E-Products — indeks ringkas; deskripsi hanya untuk top-k relevan
        if ($catalog['eproducts']) {
            $ctx .= "=== PILAR 2: KATALOG MODUL E-PRODUCTS PREMIUM ===\n";
            foreach ($order('eproducts') as $i) {
                $p = $catalog['eproducts'][$i];
                $ctx .= "- {$p['title']} | Kategori: {$p['category']} | Harga: " . $rupiah($p['price']) . " | Link: {$p['link']}\n";
                if ($p['description'] !== '' && $docScore('eproducts', $i) > 0) {
                    $ctx .= "  Deskripsi: {$p['description']}\n";
                }
            }
            $ctx .= "\n";
        }

        // 3. Kursus — indeks ringkas; deskripsi hanya untuk top-k relevan
        if ($catalog['courses']) {
            $ctx .= "=== PILAR 3: KATALOG KURSUS ONLINE PELATIHAN ===\n";
            foreach ($order('courses') as $i) {
                $c = $catalog['courses'][$i];
                $ctx .= "- {$c['title']} | Level: {$c['level']} | Kategori: {$c['category']} | Biaya: " . $rupiah($c['price']) . " (termasuk e-sertifikat) | Link: {$c['link']}\n";
                if ($c['description'] !== '' && $docScore('courses', $i) > 0) {
                    $ctx .= "  Ringkasan: {$c['description']}\n";
                }
            }
            $ctx .= "\n";
        }

        // 4. Prosedur Customer Service & Fallback
        $ctx .= "=== KEBIJAKAN LAYANAN & CUSTOMER SERVICE RESMI ===\n";
        $ctx .= "- Kontak WhatsApp Customer Service: " . $this->settings->csPhone() . " (Tautan: " . $this->settings->csWaUrl() . ")\n";
        $ctx .= "- Jam Operasional Bantuan: " . $this->settings->csHours() . "\n";

        // Basis pengetahuan yang dikelola admin: item "pinned" selalu masuk, sisanya top-3 paling relevan.
        $kb = $catalog['knowledge'] ?? [];
        if ($kb) {
            $fused = $this->fuse(
                $this->keywordRanking($catalog, $tokens, ['knowledge']),
                $this->semanticRanking($catalog, $semantic, ['knowledge'])
            );
            $hits = [];
            foreach (array_keys($fused) as $key) {
                $item = $kb[(int) substr($key, strlen('knowledge:'))] ?? null;
                if ($item && !$item['pinned']) {
                    $hits[] = ['item' => $item];
                }
                if (count($hits) >= 3) {
                    break;
                }
            }
            $this->lastRagDocs += count($hits);

            foreach (array_filter($kb, fn ($i) => $i['pinned']) as $item) {
                $ctx .= "- {$item['title']}: {$item['content']}\n";
            }
            foreach ($hits as $h) {
                $ctx .= "- {$h['item']['title']}: {$h['item']['content']}\n";
            }
        } else {
            // Basis pengetahuan kosong / tabel belum dimigrasi: pakai informasi bawaan.
            $ctx .= "- Alur Pembayaran: Mendukung QRIS (OVO, GoPay, Dana, M-Banking) dan Transfer Bank Manual.\n";
            $ctx .= "- Verifikasi Pembayaran: Verifikasi otomatis untuk gateway Tripay, dan maksimal 1x24 jam untuk transfer manual.\n";
            $ctx .= "- Refund: Diperbolehkan untuk Webinar maksimal H-3. Pengajuan kasus sengketa transaksi khusus diarahkan langsung ke Customer Service.\n";
        }
        $ctx .= "- ATURAN FALLBACK CS: Jika pertanyaan pengguna terlalu kompleks, mengenai sengketa uang, keluhan akun sensitif, atau tidak ada dalam data di atas, chatbot WAJIB menyarankan pengguna menghubungi Customer Service Amania via WhatsApp.\n\n";

        return $ctx;
    }
}
