<?php

namespace App\Services\Ai;

use App\Models\AiSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Klien Google Gemini: pemilihan model, penyusunan payload/riwayat, dan streaming SSE.
 */
class GeminiClient
{
    public const DEFAULT_MODEL = 'gemini-2.5-flash';

    private const MODELS_CACHE_KEY = 'ai_assistant:gemini_models:v1';
    private const MODELS_FAILED_KEY = 'ai_assistant:gemini_models:failed';
    private const API_BASE = 'https://generativelanguage.googleapis.com/v1beta';

    public function __construct(private AssistantSettings $settings)
    {
    }

    private function http()
    {
        return Http::withHeaders(['x-goog-api-key' => (string) config('services.gemini.api_key')])
            ->withOptions(['verify' => (bool) config('services.gemini.verify_ssl', true)]);
    }

    /**
     * Daftar model yang BISA dipilih admin, diambil dari Google (di-cache 6 jam) karena model sering dipensiunkan.
     * Hanya model teks "gemini-*" stabil yang mendukung generateContent. Jika API key belum diatur atau Google tidak
     * terjangkau, dipakai daftar cadangan AiSetting::MODELS.
     *
     * CATATAN: tampil di daftar belum menjamin model bisa dipakai (mis. "no longer available to new users");
     * gunakan testModel() untuk memastikan.
     *
     * @return array<string,string> id => label
     */
    public function availableModels(): array
    {
        if (!config('services.gemini.api_key')) {
            return AiSetting::MODELS;
        }

        // Google lambat / tidak terjangkau: jangan ulangi permintaan (timeout 10 dtk) di setiap muat halaman admin.
        if (Cache::has(self::MODELS_FAILED_KEY)) {
            return AiSetting::MODELS;
        }

        try {
            return Cache::remember(self::MODELS_CACHE_KEY, 6 * 3600, function () {
                $res = $this->http()->timeout(10)->get(self::API_BASE . '/models', ['pageSize' => 200]);
                if (!$res->ok()) {
                    throw new \RuntimeException('HTTP ' . $res->status());
                }

                $models = [];
                foreach ((array) $res->json('models', []) as $m) {
                    $id = str_replace('models/', '', (string) ($m['name'] ?? ''));
                    if (!str_starts_with($id, 'gemini-')) {
                        continue;
                    }
                    if (!in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)) {
                        continue;
                    }
                    // Buang varian khusus/tidak stabil: suara, gambar ("Nano Banana"), live, embedding, eksperimen, preview, dst.
                    // Nama tampilan ikut diperiksa karena ID model gambar tidak selalu memuat kata "image"
                    // (mis. "gemini-nano-banana-2.1").
                    $haystack = $id . ' ' . ($m['displayName'] ?? '');
                    if (preg_match('/(tts|image|banana|live|embedding|audio|transcribe|computer-use|customtools|robotics|vision|aqa|exp|preview)/i', $haystack)) {
                        continue;
                    }
                    // Alias "-latest" berpindah ke versi lain tanpa pemberitahuan: perilaku chatbot produksi bisa berubah sendiri.
                    if (str_ends_with($id, '-latest')) {
                        continue;
                    }
                    $models[$id] = ($m['displayName'] ?? $id) . ' (' . $id . ')';
                }
                if (!$models) {
                    throw new \RuntimeException('daftar model kosong');
                }
                ksort($models);

                return $models;
            });
        } catch (\Throwable $e) {
            Log::warning('Gagal mengambil daftar model Gemini, memakai daftar cadangan: ' . $e->getMessage());
            Cache::put(self::MODELS_FAILED_KEY, true, 60); // coba lagi setelah 1 menit

            return AiSetting::MODELS;
        }
    }

    public static function flushModelsCache(): void
    {
        Cache::forget(self::MODELS_CACHE_KEY);
        Cache::forget(self::MODELS_FAILED_KEY);
    }

    private const MODEL_TESTS_KEY = 'ai_assistant:model_tests:v1';

    /**
     * Hasil Tes Koneksi terakhir per model (disimpan permanen, karena juga menjadi daftar model cadangan untuk
     * pergantian otomatis), agar admin tahu model mana yang sudah terbukti.
     * Model yang belum pernah dites tidak ada di daftar ini ("belum dites").
     *
     * @return array<string, array{status:string, http_code:int, at:string}>  status: ok | quota | failed
     */
    public function testStatuses(): array
    {
        return (array) Cache::get(self::MODEL_TESTS_KEY, []);
    }

    private function rememberTest(string $model, string $status, int $httpCode): void
    {
        $all = $this->testStatuses();
        $all[$model] = ['status' => $status, 'http_code' => $httpCode, 'at' => now()->toIso8601String()];
        // Permanen: bila kedaluwarsa, model cadangan hasil tes akan hilang diam-diam dari pergantian otomatis.
        // Model yang kemudian dipensiunkan Google tetap aman: 404 membuatnya otomatis dilewati.
        Cache::forever(self::MODEL_TESTS_KEY, $all);
    }

    /**
     * Uji apakah model benar-benar bisa dipakai oleh API key ini (permintaan kecil, tanpa streaming).
     *
     * @return array{ok:bool, http_code:int, message:string, latency_ms:int}
     */
    public function testModel(string $model): array
    {
        if (!config('services.gemini.api_key')) {
            return ['ok' => false, 'http_code' => 0, 'message' => 'GEMINI_API_KEY belum diatur di file .env server.', 'latency_ms' => 0];
        }

        $payload = [
            'contents' => [['role' => 'user', 'parts' => [['text' => 'Balas satu kata saja: halo']]]],
            'generationConfig' => ['maxOutputTokens' => 64],
        ];
        if (str_contains($model, 'flash')) {
            $payload['generationConfig']['thinkingConfig'] = ['thinkingBudget' => 0];
        }

        $start = microtime(true);
        try {
            $res = $this->http()->timeout(20)->post(self::API_BASE . "/models/{$model}:generateContent", $payload);
        } catch (\Throwable $e) {
            return ['ok' => false, 'http_code' => 0, 'message' => 'Tidak dapat terhubung ke Google: ' . $e->getMessage(), 'latency_ms' => 0];
        }
        $ms = (int) round((microtime(true) - $start) * 1000);

        if ($res->ok()) {
            $this->rememberTest($model, 'ok', 200);
            Cache::forget(self::UNAVAILABLE_KEY . $model); // terbukti bisa dipakai lagi: jangan dilewati

            return ['ok' => true, 'http_code' => 200, 'status' => 'ok', 'message' => 'Model berfungsi dan merespons dengan baik.', 'latency_ms' => $ms];
        }

        $detail = (string) $res->json('error.message', '');
        $reason = match ($res->status()) {
            404     => 'Model tidak tersedia untuk API key ini (mungkin sudah dipensiunkan). Pilih model lain.',
            429     => 'Kuota API habis atau terlalu banyak permintaan. Tunggu atau periksa paket/billing Google AI.',
            400     => 'Permintaan ditolak (periksa API key dan nama model).',
            401, 403 => 'API key tidak valid atau tidak punya akses ke model ini.',
            default => 'Google mengembalikan kesalahan.',
        };

        // 429 = kuota/laju habis (model sendiri bisa saja sehat): dibedakan dari kegagalan sungguhan (404/400/403, dst.).
        // Kecuali "limit: 0": model ini memang tidak punya kuota gratis untuk API key ini, jadi tidak layak jadi cadangan.
        $noFreeQuota = $res->status() === 429 && preg_match('/limit:\s*0\b/', $detail . ' ' . $res->body());
        if ($noFreeQuota) {
            $reason = 'Model ini tidak memiliki kuota gratis untuk API key ini.';
        }
        $status = $res->status() === 429 && !$noFreeQuota ? 'quota' : 'failed';
        $this->rememberTest($model, $status, $res->status());
        if ($status === 'quota') {
            // Langsung dilewati oleh pergantian otomatis (tanpa membuang satu percobaan pada pertanyaan pengguna).
            $this->markUnavailable($model, 429, $detail . ' ' . $res->body());
        }

        return ['ok' => false, 'http_code' => $res->status(), 'status' => $status, 'message' => $reason . ($detail !== '' ? ' (' . mb_substr($detail, 0, 140) . ')' : ''), 'latency_ms' => $ms];
    }


    /**
     * Susun payload lengkap untuk Gemini (instruksi sistem, riwayat, dan konfigurasi generasi dari pengaturan admin).
     */
    public function buildPayload(string $systemPrompt, array $history, string $message, string $model): array
    {
        $settings = $this->settings->all();

        $payload = [
            'system_instruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => $this->buildContents($history, $message),
            'generationConfig' => [
                'temperature'     => (float) $settings['temperature'],
                'topP'            => 0.9,
                // Gemini 2.5 menghitung token "thinking" ke dalam batas output, jadi diberi ruang lebih.
                'maxOutputTokens' => (int) $settings['max_output_tokens'],
            ],
        ];

        return $this->adaptPayload($payload, $model);
    }

    /**
     * Sesuaikan konfigurasi generasi dengan jenis model (dipakai juga saat beralih ke model cadangan).
     */
    public function adaptPayload(array $payload, string $model): array
    {
        $config = $payload['generationConfig'] ?? [];
        unset($config['thinkingConfig']);
        $config['maxOutputTokens'] = (int) $this->settings->all()['max_output_tokens'];

        if (str_contains($model, 'flash')) {
            // Chatbot layanan informasi tidak membutuhkan "thinking"; matikan agar cepat & hemat token.
            $config['thinkingConfig'] = ['thinkingBudget' => 0];
        } elseif (str_contains($model, 'pro')) {
            // Model Pro selalu "berpikir" dan token-nya ikut batas output: beri ruang minimal agar jawaban tidak terpotong.
            $config['maxOutputTokens'] = max($config['maxOutputTokens'], 4096);
        }
        $payload['generationConfig'] = $config;

        return $payload;
    }

    /** Model cadangan bawaan (tersedia di tier gratis) bila model pilihan admin tidak bisa dipakai. */
    public const FALLBACK_MODELS = [self::DEFAULT_MODEL, 'gemini-2.5-flash-lite'];

    /** Batas model yang dicoba per pertanyaan agar pengguna tidak menunggu terlalu lama. */
    public const MAX_MODEL_ATTEMPTS = 3;

    private const UNAVAILABLE_KEY = 'ai_assistant:model_unavailable:';

    private const SLOW_STRIKES_KEY = 'ai_assistant:model_slow_strikes:';

    /** Model menjawab normal: hapus hitungan "lambat" agar jeda berikutnya mulai lagi dari 10 menit. */
    public function markHealthy(string $model): void
    {
        Cache::forget(self::SLOW_STRIKES_KEY . $model);
    }

    /**
     * Urutan model yang dicoba: model pilihan admin, lalu model yang lulus Tes Koneksi (Flash didahulukan,
     * Pro terakhir karena kuota gratisnya kecil dan lambat), lalu cadangan bawaan. Model yang sedang
     * ditandai habis kuota/tidak tersedia dilewati sampai masa tunggunya selesai.
     *
     * @return list<string>
     */
    public function modelChain(string $primary): array
    {
        // "quota" juga ikut: model terbukti ada untuk API key ini, hanya kuotanya sempat habis saat dites.
        $tested = array_keys(array_filter($this->testStatuses(), fn ($t) => in_array($t['status'] ?? '', ['ok', 'quota'], true)));
        usort($tested, fn ($a, $b) => (int) str_contains($a, 'pro') <=> (int) str_contains($b, 'pro'));

        // Cadangan bawaan yang terbukti GAGAL untuk API key ini (mis. tanpa kuota gratis) tidak dicoba.
        // Model pilihan admin tetap dicoba lebih dulu (keputusan admin).
        $statuses = $this->testStatuses();
        $fallbacks = array_filter(self::FALLBACK_MODELS, fn ($m) => ($statuses[$m]['status'] ?? '') !== 'failed');

        $chain = array_values(array_unique(array_merge([$primary], $tested, $fallbacks)));
        $chain = array_values(array_filter($chain, fn ($m) => !$this->isUnavailable($m)));

        return array_slice($chain, 0, self::MAX_MODEL_ATTEMPTS);
    }

    /**
     * Penemuan model otomatis (dijadwalkan harian): tes setiap model teks yang ditawarkan Google untuk API key ini,
     * sehingga model yang bisa dipakai langsung masuk daftar cadangan tanpa admin menekan Tes Koneksi.
     * Satu permintaan kecil per model per hari. Model yang sedang ditandai habis kuota dilewati (tidak membuang kuota).
     *
     * @return array<string, string>  model => ok | quota | failed | skipped
     */
    public function discoverModels(?callable $pause = null): array
    {
        if (!config('services.gemini.api_key')) {
            return [];
        }

        self::flushModelsCache(); // ambil daftar terbaru dari Google (model baru/pensiun)
        $pause ??= fn () => usleep(1_500_000); // jeda agar tidak menabrak batas per menit

        $out = [];
        foreach (array_keys($this->availableModels()) as $i => $model) {
            if ($this->isUnavailable($model)) {
                $out[$model] = 'skipped';
                continue;
            }
            if ($i > 0) {
                $pause();
            }
            $out[$model] = $this->testModel($model)['status'] ?? 'failed';
        }

        // Model yang tidak lagi ditawarkan Google dibuang dari hasil tes (agar tidak dicoba sebagai cadangan).
        // Hanya bila daftar dari Google berhasil diambil; daftar cadangan statis tidak boleh menghapus hasil tes.
        if (!Cache::has(self::MODELS_FAILED_KEY)) {
            $all = array_intersect_key($this->testStatuses(), $this->availableModels() + array_flip(self::FALLBACK_MODELS));
            Cache::forever(self::MODEL_TESTS_KEY, $all);
        }
        Cache::forever(self::DISCOVERED_AT_KEY, now()->toIso8601String());

        return $out;
    }

    private const DISCOVERED_AT_KEY = 'ai_assistant:models_discovered_at';

    public function lastDiscoveryAt(): ?string
    {
        return Cache::get(self::DISCOVERED_AT_KEY);
    }

    public function isUnavailable(string $model): bool
    {
        return Cache::has(self::UNAVAILABLE_KEY . $model);
    }

    /**
     * Tandai model sementara tidak dipakai. Kuota harian (429 "PerDay") ditunggu sampai Google mereset kuota
     * (tengah malam waktu Pasifik ≈ 14.00/15.00 WIB); batas per menit cukup ditunggu 1 menit; model yang
     * tidak tersedia untuk API key ini (404) dicoba lagi 6 jam kemudian.
     */
    public function markUnavailable(string $model, int $httpCode, string $errorBody = ''): void
    {
        if ($httpCode === 429) {
            $until = str_contains($errorBody, 'PerDay')
                ? now('America/Los_Angeles')->addDay()->startOfDay()
                : now()->addMinute();
        } elseif ($httpCode === 0) {
            // Lambat/tidak merespons: dilewati 10 menit, berlipat ganda bila terus lambat (10, 20, 40 ... maks. 6 jam),
            // agar model yang konsisten lambat tidak terus membuat penanya menunggu. Pulih normal → hitungan direset.
            $strikes = (int) Cache::get(self::SLOW_STRIKES_KEY . $model, 0) + 1;
            Cache::put(self::SLOW_STRIKES_KEY . $model, $strikes, now()->addDay());
            $until = now()->addMinutes(min(360, 10 * 2 ** ($strikes - 1)));
        } else {
            $until = now()->addHours(6);
        }

        Cache::put(self::UNAVAILABLE_KEY . $model, ['http_code' => $httpCode, 'until' => $until->toIso8601String()], $until);
    }

    /**
     * Model yang sedang dilewati otomatis (untuk ditampilkan di halaman admin).
     *
     * @return array<string, array{http_code:int, until:string}>
     */
    public function unavailableModels(array $models): array
    {
        $out = [];
        foreach ($models as $m) {
            if ($info = Cache::get(self::UNAVAILABLE_KEY . $m)) {
                $out[$m] = $info;
            }
        }

        return $out;
    }

    /**
     * Tentukan model Gemini; model lama yang sudah deprecated dialihkan ke default.
     */
    public function resolveModel(): string
    {
        // Model dipilih admin; jika belum pernah diatur, default-nya mengikuti GEMINI_MODEL di .env.
        $model = $this->settings->all()['model'] ?: self::DEFAULT_MODEL;

        if (in_array($model, ['gemini-1.5-flash', 'gemini-1.5-pro', 'gemini-1.0-pro', 'gemini-2.0-flash'], true)) {
            return self::DEFAULT_MODEL;
        }

        return $model;
    }

    /**
     * Susun `contents` untuk Gemini dari riwayat chat + pesan terbaru.
     *
     * Aturan Gemini yang dijaga di sini:
     *  - percakapan harus diawali role `user` (sapaan awal bot dibuang),
     *  - role tidak boleh berurutan sama (digabung),
     *  - pesan terbaru tidak boleh terkirim ganda jika frontend sudah menyertakannya di history.
     */
    public function buildContents(array $history, string $message): array
    {
        $turns = [];
        foreach (array_slice($history, -8) as $msg) {
            $text = trim((string) ($msg['content'] ?? ''));
            if ($text === '') {
                continue;
            }
            $turns[] = [
                'role' => (($msg['role'] ?? 'user') === 'user') ? 'user' : 'model',
                'text' => $text,
            ];
        }

        // Buang duplikat: frontend lama mengirim pesan terbaru di dalam history juga.
        $last = end($turns);
        if ($last && $last['role'] === 'user' && $last['text'] === $message) {
            array_pop($turns);
        }

        $turns[] = ['role' => 'user', 'text' => $message];

        // Harus diawali `user`.
        while ($turns && $turns[0]['role'] !== 'user') {
            array_shift($turns);
        }

        // Gabungkan role berurutan yang sama.
        $merged = [];
        foreach ($turns as $turn) {
            $lastIdx = count($merged) - 1;
            if ($lastIdx >= 0 && $merged[$lastIdx]['role'] === $turn['role']) {
                $merged[$lastIdx]['text'] .= "\n" . $turn['text'];
            } else {
                $merged[] = $turn;
            }
        }

        return array_map(fn ($t) => [
            'role'  => $t['role'],
            'parts' => [['text' => $t['text']]],
        ], $merged);
    }

    /**
     * Panggil Gemini (streamGenerateContent) dan teruskan setiap potongan teks secara langsung
     * ke klien lewat callback $emit (streaming sungguhan, bukan buffer penuh).
     *
     * $shouldStop (opsional): dipanggil rutin; jika mengembalikan true, transfer dibatalkan (mis. kebocoran prompt terdeteksi).
     *
     * @return array{http_code:int, curl_err:string, emitted:bool, aborted:bool, error_body:string, finish_reason:string, tokens_in:?int, tokens_out:?int}
     */
    public function stream(array $payload, string $model, string $apiKey, callable $emit, ?callable $shouldStop = null, float $firstTokenTimeout = 0): array
    {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':streamGenerateContent?alt=sse';

        $buffer = '';
        $errorBody = '';
        $emitted = false;
        $aborted = false;
        $slow = false; // true jika kata pertama tidak datang dalam $firstTokenTimeout detik (model "menggantung")
        $startedAt = microtime(true);
        $lastPing = microtime(true);
        $finishReason = '';
        $usage = []; // usageMetadata dari Gemini: token ASLI yang dipakai (frame terakhir yang memuatnya)

        $processLine = function (string $line) use (&$emitted, &$finishReason, &$usage, $emit) {
            $line = rtrim($line, "\r");
            if (!str_starts_with($line, 'data:')) {
                return;
            }
            $json = json_decode(trim(substr($line, 5)), true);
            if (!is_array($json)) {
                return;
            }

            $text = '';
            foreach ($json['candidates'][0]['content']['parts'] ?? [] as $part) {
                if (!empty($part['thought'])) {
                    continue; // lewati ringkasan "thinking" jika ada
                }
                $text .= $part['text'] ?? '';
            }
            if (!empty($json['candidates'][0]['finishReason'])) {
                $finishReason = $json['candidates'][0]['finishReason'];
            }
            if (!empty($json['usageMetadata']) && is_array($json['usageMetadata'])) {
                $usage = $json['usageMetadata'];
            }
            if ($text !== '') {
                $emitted = true;
                $emit($text);
            }
        };

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $apiKey, // key lewat header, bukan di URL (tidak masuk log)
            ],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 60,
            // Set GEMINI_VERIFY_SSL=false di .env LOCAL saja bila Laragon belum punya CA bundle (cURL error 60).
            CURLOPT_SSL_VERIFYPEER => (bool) config('services.gemini.verify_ssl', true),
            CURLOPT_SSL_VERIFYHOST => config('services.gemini.verify_ssl', true) ? 2 : 0,
            // PHP baru tahu klien putus saat MENULIS output, padahal Gemini bisa diam beberapa detik di antara potongan.
            // Callback progres (dipanggil rutin oleh cURL) mengirim ping SSE kecil tiap ~1 detik supaya pemutusan
            // terdeteksi cepat dan transfer dibatalkan (komentar SSE ": ping" diabaikan oleh klien).
            CURLOPT_NOPROGRESS       => false,
            CURLOPT_PROGRESSFUNCTION => function () use (&$aborted, &$lastPing, &$slow, &$emitted, $startedAt, $firstTokenTimeout, $shouldStop) {
                if ($shouldStop && $shouldStop()) {
                    $aborted = true;
                    return 1;
                }
                $now = microtime(true);
                // Belum ada satu kata pun setelah batas waktu: hentikan agar bisa beralih ke model lain
                // (bukan menunggu batas 60 detik penuh per model).
                if ($firstTokenTimeout > 0 && !$emitted && $now - $startedAt > $firstTokenTimeout) {
                    $slow = true;
                    return 1;
                }
                if ($now - $lastPing < 1.0) {
                    return 0;
                }
                $lastPing = $now;
                echo ": ping\n\n";
                SseOutput::flush();
                if (connection_aborted()) {
                    $aborted = true;
                    return 1; // non-zero = batalkan transfer
                }

                return 0;
            },
            CURLOPT_WRITEFUNCTION  => function ($ch, $data) use (&$buffer, &$errorBody, &$aborted, $processLine, $shouldStop) {
                // Klien memutus koneksi (tombol Stop / tab ditutup): hentikan transfer dari Gemini agar token tidak terbuang.
                // Mengembalikan 0 (≠ panjang data) membuat cURL membatalkan transfer.
                if (connection_aborted() || ($shouldStop && $shouldStop())) {
                    $aborted = true;
                    return 0;
                }

                if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) {
                    $errorBody .= $data; // simpan body error untuk log, jangan dikirim ke user
                    return strlen($data);
                }

                $buffer .= $data;
                // Proses hanya baris utuh; sisa baris yang terpotong menunggu chunk berikutnya.
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $processLine(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                    if ($shouldStop && $shouldStop()) { // mis. canary terdeteksi pada potongan ini
                        $aborted = true;
                        return 0;
                    }
                }

                return strlen($data);
            },
        ]);

        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = $aborted ? '' : curl_error($ch); // error "write" akibat pembatalan kita sendiri bukan kegagalan
        curl_close($ch);
        if ($slow) {
            $curlErr = 'first_token_timeout';
            $httpCode = 0;
        }

        if ($httpCode === 200 && !$aborted && trim($buffer) !== '') {
            $processLine($buffer); // baris terakhir tanpa newline
        }

        return [
            'http_code'     => $httpCode,
            'curl_err'      => $curlErr,
            'emitted'       => $emitted,
            'aborted'       => $aborted,
            'error_body'    => $errorBody,
            'finish_reason' => $finishReason,
            // Token asli dari Gemini (null bila tidak dilaporkan). Keluaran = jawaban + token "berpikir" (ikut ditagihkan).
            'tokens_in'     => isset($usage['promptTokenCount']) ? (int) $usage['promptTokenCount'] : null,
            'tokens_out'    => isset($usage['candidatesTokenCount']) || isset($usage['thoughtsTokenCount'])
                ? (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0)
                : null,
        ];
    }
}
