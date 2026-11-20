<?php

namespace App\Services\Ai;

/**
 * Router tiga tingkat berbasis aturan + skor keyakinan.
 *
 * Prinsip "keraguan naik ke LLM": sebuah pesan hanya dijawab TANPA LLM (tingkat A) bila SEMUA yang berikut benar:
 *   - maksudnya tegas dan sederhana (sapaan, terima kasih, kontak CS, kode tiket, "tiket saya", daftar webinar/kursus/e-product, FAQ persis),
 *   - tidak ada indikator kompleksitas (minta rekomendasi/alasan/perbandingan, keluhan, rujukan ke percakapan sebelumnya, kata topik asing),
 *   - skor keyakinan >= ambang (pengaturan `routing_threshold`).
 * Domain jelas tetapi keyakinan kurang → B (konteks kecil). Selain itu → C (konteks penuh).
 */
class QueryRouter
{
    // ── Kosakata domain (selaras dengan mesin lokal) ──
    private const EVENT    = ['webinar', 'event', 'seminar', 'acara', 'workshop', 'kuota', 'jadwal'];
    private const EPRODUCT = ['e-product', 'eproduct', 'e product', 'e-products', 'modul', 'ebook', 'e-book', 'e book', 'template', 'buku'];
    private const COURSE   = ['kursus', 'course', 'kelas', 'pelatihan'];   // "belajar"/"sertifikat" terlalu umum (webinar & e-product juga memakainya)
    private const POLICY   = ['cara daftar', 'cara bayar', 'qris', 'transfer', 'pembayaran', 'bayar', 'refund', 'pengembalian dana', 'kebijakan', 'syarat'];
    private const TX       = ['tiket saya', 'transaksi saya', 'status tiket', 'status pendaftaran', 'pesanan saya', 'riwayat transaksi',
                              'cek tiket', 'cek transaksi', 'invoice saya', 'pembelian saya', 'pendaftaran saya', 'tiket aktif'];
    private const CS       = ['customer service', 'call center', 'kontak', 'hubungi', 'menghubungi', 'whatsapp', 'nomor wa', 'nomor cs', 'nomor admin'];
    private const CS_WHOLE = ['cs', 'admin', 'wa'];

    /** Tanda pertanyaan "berat": butuh penalaran/penanganan manusia → tidak boleh dijawab templat. */
    private const STRONG = ['rekomendasi', 'rekomendasikan', 'rekomen', 'cocok', 'bandingkan', 'perbandingan', 'perbedaan', 'beda', 'bedanya',
                            'kenapa', 'mengapa', 'jelaskan', 'jelasin', 'pemula', 'ditolak', 'komplain', 'sengketa', 'gagal', 'tidak bisa',
                            'nggak bisa', 'gak bisa', 'belum masuk', 'salah', 'bagaimana', 'gimana', 'terbaik', 'sebaiknya', 'saran', 'tips',
                            'lebih baik', 'kerja sama', 'kerjasama', 'b2b', 'instruktur', 'lupa password', 'pengembalian dana', 'refund',
                            'mana yang', 'atau', 'versus', 'vs', 'rusak', 'error', 'bug', 'hilang', 'batal', 'ubah', 'ganti'];
    /** Cakupan luas / beberapa permintaan sekaligus: paling aman dijawab dengan konteks penuh. */
    private const BROAD = ['semua layanan', 'seluruh layanan', 'semua fitur', 'sekaligus', 'beserta', 'lengkap dengan', 'secara keseluruhan', 'sejarah', 'pendiri', 'lowongan'];
    /** Tanda lemah: sedikit menurunkan keyakinan. */
    private const WEAK = ['bantuan', 'kendala', 'masalah', 'detail', 'lengkap', 'rinci'];
    /** Pertanyaan tentang ATRIBUT/penyaring tertentu ("ada sertifikatnya?", "yang gratis"): daftar katalog polos belum tentu menjawabnya. */
    private const ATTR = ['sertifikat', 'e-sertifikat', 'durasi', 'silabus', 'kurikulum', 'materi', 'level', 'diskon', 'gratis', 'promo', 'lisensi',
                         'akses', 'cicilan', 'syarat', 'lokasi', 'venue', 'pembicara', 'narasumber', 'speaker', 'murah', 'termurah', 'berbayar', 'premium'];
    /** Penanda permintaan sederhana: menaikkan keyakinan. */
    private const CUE = ['tampilkan', 'tunjukkan', 'tunjukan', 'lihat', 'daftar', 'list', 'apa saja', 'tersedia', 'jadwal', 'sisa', 'kuota',
                         'harga', 'berapa', 'cek', 'status', 'kontak', 'nomor', 'hubungi', 'menghubungi', 'katalog', 'ada'];
    private const CUE_STRONG_SIMPLE = ['hubungi', 'menghubungi', 'kontak', 'nomor', 'tampilkan', 'tunjukkan', 'tunjukan', 'cek', 'status', 'sisa', 'jadwal', 'kuota'];

    private const GREETING = ['halo', 'hallo', 'hai', 'hi', 'hello', 'hey', 'assalamualaikum', 'assalamu\'alaikum', 'permisi', 'selamat pagi', 'selamat siang',
                              'selamat sore', 'selamat malam', 'selamat datang', 'pagi', 'siang', 'sore', 'malam', 'om swastiastu'];
    private const THANKS    = ['terima kasih', 'terimakasih', 'makasih', 'makasi', 'thanks', 'thank you', 'thx', 'trims', 'tengkyu', 'mantap', 'oke', 'ok', 'siap', 'baik', 'sip', 'oke deh'];

    /** Kata pengisi netral: tidak membawa topik baru (sopan santun, kata ganti, kata tanya umum, kata sifat layanan). */
    private const FILLER = ['yang', 'dan', 'atau', 'untuk', 'dengan', 'dari', 'dalam', 'pada', 'saya', 'aku', 'kamu', 'anda', 'kak', 'kakak', 'min',
                            'apa', 'apakah', 'berapa', 'kapan', 'dimana', 'mana', 'adalah', 'itu', 'ini', 'akan', 'bisa', 'tolong', 'mohon', 'minta',
                            'mau', 'ingin', 'pengen', 'boleh', 'tentang', 'seperti', 'sudah', 'belum', 'masih', 'lagi', 'juga', 'dong', 'sih', 'deh',
                            'nih', 'ya', 'yaa', 'nya', 'tanya', 'nanya', 'bertanya', 'pertanyaan', 'info', 'informasi', 'daring', 'online', 'digital',
                            'khusus', 'langsung', 'segera', 'sekarang', 'kursi', 'slot', 'platform', 'amania', 'ada', 'adakah', 'terbaru', 'saat',
                            'semua', 'seluruh', 'tersedia', 'please', 'pls', 'dapat', 'bagi', 'ke', 'di', 'the', 'and', 'for', 'punya', 'dong', 'kah',
                            'lah', 'kalau', 'kalo', 'jika', 'nanti', 'hari', 'ini', 'tiket', 'invoice', 'kode', 'nomor', 'milik', 'tadi', 'tersebut', 'sebelumnya', 'lainnya', 'pertama', 'kedua', 'ketiga', 'terakhir', 'banyak', 'sekali', 'sangat', 'banget', 'bgt', 'atas', 'bantuannya'];

    public function __construct(
        private AssistantSettings $settings,
        private KnowledgeBase $kb,
        private RouteCalibrator $calibrator,
    ) {
    }

    /**
     * @param mixed $user    pengguna login atau null
     * @param array $history riwayat percakapan sebelum pesan ini (tiap item punya 'role' dan 'content')
     */
    public function route(string $message, $user = null, array $history = []): RouteDecision
    {
        $cfg = $this->settings->all();
        if (empty($cfg['smart_routing'])) {
            return RouteDecision::full('smart_routing_off');
        }
        $threshold = min(0.99, max(0.5, (float) ($cfg['routing_threshold'] ?? 0.85)));

        $raw = trim($message);
        if ($raw === '' || mb_strlen($raw) > 300) {
            return RouteDecision::full('empty_or_long');
        }
        $q = mb_strtolower(preg_replace('/\s+/u', ' ', $raw));

        // ── Sinyal dasar ──
        $hasCode = (bool) preg_match('/\b((?:TK|INV)-[A-Z0-9][A-Z0-9-]*)/i', $raw, $m);
        $code    = $hasCode ? strtoupper($m[1]) : null;

        $dom = [
            'event'    => $this->has($q, self::EVENT),
            'eproduct' => $this->has($q, self::EPRODUCT),
            'course'   => $this->has($q, self::COURSE),
        ];
        $policy  = $this->has($q, self::POLICY);
        $tx      = $this->has($q, self::TX);
        $cs      = $this->has($q, self::CS) || $this->has($q, self::CS_WHOLE, true);
        $strong  = $this->has($q, self::STRONG, false) || $this->has($q, ['atau', 'vs'], true);
        $weakN   = $this->count($q, self::WEAK);
        $cue     = $this->has($q, self::CUE) || $this->has($q, ['ada'], true);
        $simple  = $this->has($q, self::CUE_STRONG_SIMPLE);
        $greet   = $this->has($q, self::GREETING, true);
        $thanks  = $this->has($q, self::THANKS, true);
        $wordCnt = count(preg_split('/[^\p{L}\p{N}-]+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        $contentDomains = array_keys(array_filter($dom));
        $residual = $this->residual($q);

        $anaphoric = $history !== [] && (
            (bool) preg_match('/(?<![\p{L}\p{N}])(itu|tadi|tersebut|sebelumnya|lainnya|yang (?:pertama|kedua|ketiga|terakhir)|tadi)(?![\p{L}\p{N}])/u', $q)
            || ($wordCnt <= 2 && !$contentDomains && !$hasCode && !$greet && !$thanks)
        );

        $signals = [];
        $penalty = 0.0;
        $residPenalty = 0.0;
        if ($strong)               { $penalty += 0.35; $signals[] = 'strong_word'; }
        if ($wordCnt > 12)         { $penalty += 0.20; $signals[] = 'long_message'; }
        if ($anaphoric)            { $penalty += 0.60; $signals[] = 'anaphoric'; }
        if ($weakN > 0)            { $penalty += min(0.08, 0.04 * $weakN); $signals[] = 'weak_word'; }
        $attrN = $this->count($q, self::ATTR);
        if ($attrN > 0) {
            $penalty += 0.15;
            $signals[] = 'attribute_question';
        }
        if ($residual > 0) {
            $residPenalty = $residual >= 3 ? 0.30 : 0.15;
            $penalty += $residPenalty;
            $signals[] = 'residual_topic';
        }

        // ── 0. Tindak lanjut percakapan / cakupan luas → konteks penuh ──
        // Rujukan ke percakapan sebelumnya ("yang tadi", "yang kedua") tidak bisa ditentukan domainnya dari kata kunci pesan ini
        // (yang dirujuk bisa saja domain lain), jadi seluruh konteks harus tersedia: keraguan naik ke LLM.
        if ($anaphoric) {
            return RouteDecision::full('follow_up', array_merge($signals, ['follow_up']), 0.2);
        }
        if ($this->has($q, self::BROAD)) {
            return RouteDecision::full('broad_scope', array_merge($signals, ['broad_scope']), 0.3);
        }

        // ── 1. Kode tiket / invoice ──
        if ($hasCode) {
            if (count($contentDomains) > 0 || $cs) {
                // Kode + topik lain (mis. "kode TK-1 ... webinar apa") → gabungan; serahkan ke LLM.
                return $this->decide($threshold, 'ticket_lookup', 'ticket', 0.95 - 0.45, array_merge($signals, ['mixed']), ['code' => $code], 'code_mixed');
            }
            $conf = 0.95 - $penalty;

            return $this->decide($threshold, 'ticket_lookup', 'ticket', $conf, $signals, ['code' => $code], 'code');
        }

        // ── 2. Sapaan / terima kasih (hanya bila TIDAK ada isi lain) ──
        $nothingElse = !$contentDomains && !$policy && !$tx && !$cs && !$strong && $residual === 0 && !$anaphoric;
        if ($nothingElse && $thanks && !$greet && $wordCnt <= 6) {
            return $this->decide($threshold, 'thanks', 'chitchat', 0.97, $signals, [], 'thanks');
        }
        if ($nothingElse && $greet && $wordCnt <= 8) {
            return $this->decide($threshold, 'greeting', 'chitchat', 0.97, $signals, [], 'greeting');
        }

        // ── 3. Lebih dari satu domain konten (atau konten + CS/transaksi) → ambigu → konteks penuh ──
        $domainCount = count($contentDomains) + ($tx ? 1 : 0) + ($cs && !$tx ? 1 : 0);
        if ($domainCount > 1) {
            return RouteDecision::full('multi_domain', array_merge($signals, ['multi_domain']), 0.3);
        }

        // ── 4. Transaksi milik pengguna ──
        if ($tx) {
            $conf = 0.88 + ($simple ? 0.08 : 0.0) - $penalty;

            return $this->decide($threshold, 'my_transactions', 'ticket', $conf, $signals, [], 'tx');
        }

        // ── 5. Kontak Customer Service ──
        if ($cs) {
            $conf = 0.88 + ($simple ? 0.05 : 0.0) - $penalty;

            return $this->decide($threshold, 'cs_contact', 'cs', $conf, $signals, [], 'cs');
        }

        // ── 6. Katalog: webinar / kursus / e-product ──
        if (count($contentDomains) === 1) {
            $d = $contentDomains[0];
            $base = $d === 'event' ? 0.80 : 0.78;
            $conf = $base + ($simple || $cue ? 0.08 : 0.0) + ($wordCnt <= 6 ? 0.05 : 0.0) - $penalty;
            $intent = ['event' => 'event_info', 'course' => 'course_info', 'eproduct' => 'eproduct_info'][$d];
            if ($policy) {
                // Domain katalog + topik pembayaran/kebijakan: bukan sekadar daftar katalog.
                return $this->decide($threshold, $intent, $d, min($conf, 0.6), array_merge($signals, ['policy_mixed']), [], 'catalog_policy');
            }

            return $this->decide($threshold, $intent, $d, $conf, $signals, [], 'catalog');
        }

        // ── 7. FAQ persis dari basis pengetahuan admin ──
        $faq = $this->kb->matchFaq($raw);
        if ($faq !== null) {
            // Kata asing pada FAQ sudah "dijelaskan" oleh kecocokan judul/kata kunci, jadi penalti kata sisa tidak berlaku.
            $conf = 0.55 + 0.40 * $faq['coverage'] - ($penalty - $residPenalty);
            $dec = $this->decide($threshold, 'faq', 'policy', $conf, $signals, ['faq' => $faq], 'faq');
            if ($dec->tier !== RouteDecision::TIER_A && $conf < 0.5) {
                return RouteDecision::full('faq_low_confidence', $signals, max(0.0, $conf));
            }

            return $dec;
        }

        // ── 8. Topik kebijakan/pembayaran tanpa FAQ persis → LLM konteks kebijakan ──
        if ($policy) {
            return new RouteDecision(RouteDecision::TIER_B, 'policy_question', 'policy', max(0.0, 0.6 - $penalty), $signals, [], 'policy_no_faq');
        }

        return RouteDecision::full('no_clear_intent', $signals, 0.2);
    }

    /** Terapkan ambang: >= ambang → A; ada domain → B; selain itu → C. */
    private function decide(float $threshold, string $intent, string $domain, float $conf, array $signals, array $entities, string $reason): RouteDecision
    {
        $conf = round(max(0.0, min(0.99, $conf)), 3);
        // Kalibrasi adaptif: ambang intent ini hanya boleh NAIK (lebih hati-hati) berdasarkan ketidakpuasan pengguna pada log.
        $boost = $this->calibrator->boostFor($intent);
        if ($boost > 0) {
            $threshold = min(0.99, $threshold + $boost);
            $signals[] = 'calibrated+' . number_format($boost, 2);
        }
        $tier = $conf >= $threshold ? RouteDecision::TIER_A : RouteDecision::TIER_B;

        return new RouteDecision($tier, $intent, $domain, $conf, $signals, $entities, $reason);
    }

    // ───────────── util pencocokan ─────────────

    /** Ada istilah yang cocok? Batas kata di awal; $whole = juga di akhir (kata pendek: "cs"). */
    private function has(string $q, array $terms, bool $whole = false): bool
    {
        return $this->count($q, $terms, $whole) > 0;
    }

    private function count(string $q, array $terms, bool $whole = false): int
    {
        $n = 0;
        foreach ($terms as $t) {
            $re = '/(?<![\p{L}\p{N}])' . preg_quote($t, '/') . ($whole ? '(?![\p{L}\p{N}])' : '') . '/u';
            if (preg_match($re, $q)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Jumlah kata "topikal" yang TIDAK dikenal (bukan kosakata domain, sopan santun, atau pengisi).
     * Contoh: "ada kursus python?" → "python" (1). Kata asing berarti pertanyaan lebih spesifik dari sekadar daftar katalog.
     */
    private function residual(string $q): int
    {
        $vocab = array_merge(self::EVENT, self::EPRODUCT, self::COURSE, self::POLICY, self::TX, self::CS, self::CS_WHOLE,
            self::CUE, self::GREETING, self::THANKS, self::WEAK, self::ATTR, self::STRONG);
        usort($vocab, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $rest = $q;
        foreach ($vocab as $t) {
            $rest = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($t, '/') . '[\p{L}]{0,4}(?![\p{L}\p{N}])/u', ' ', $rest) ?? $rest;
        }
        $rest = preg_replace('/(?:tk|inv)-[a-z0-9-]+/iu', ' ', $rest) ?? $rest;

        $n = 0;
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $rest, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            if (mb_strlen($w) >= 3 && !in_array($w, self::FILLER, true)) {
                $n++;
            }
        }

        return $n;
    }
}
