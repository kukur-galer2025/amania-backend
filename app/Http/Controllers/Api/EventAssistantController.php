<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ai\AssistantSettings;
use App\Services\Ai\DeterministicResponder;
use App\Services\Ai\GeminiClient;
use App\Services\Ai\KnowledgeBase;
use App\Services\Ai\LocalIntentEngine;
use App\Services\Ai\PromptBuilder;
use App\Services\Ai\PromptGuard;
use App\Services\Ai\QueryRouter;
use App\Services\Ai\RouteDecision;
use App\Services\Ai\SseOutput;
use App\Services\Ai\TransactionLookup;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * ============================================================================
 * AMANIA UNIFIED DIGITAL PLATFORM ASSISTANT
 * Arsitektur Hibrida Retrieval-Augmented Generation (Hybrid RAG) dengan 
 * Integrasi Data Transaksional Dinamis pada Chatbot Layanan Informasi 
 * Platform Layanan Digital Terpadu
 * ============================================================================
 * 
 * Sesuai judul paper penelitian:
 * "Arsitektur Hibrida Retrieval-Augmented Generation dengan Integrasi Data 
 *  Transaksional Dinamis pada Chatbot Layanan Informasi Platform Layanan Digital Terpadu"
 * 
 * Pilar Layanan Digital Terpadu Amania:
 * 1. Penyelenggaraan Webinar & Seminar Daring (Events / Digital Webinars)
 * 2. Modul Komersial E-Products Premium (E-Books, Templates, Bundles, Coding Assets)
 * 3. Kelas Pelatihan Kursus Online (Courses, Lessons, Exams, Sertifikasi Kompetensi)
 * 
 * Pipeline Arsitektur:
 * 1. Multi-Entity Extraction: Ekstraksi tiket (TK-...), invoice kursus/e-product (INV-...), kuota, dsb.
 * 2. Multi-Domain Knowledge Retrieval (RAG): Katalog seminar/webinar, modul e-product, kelas kursus, silabus, FAQ platform terpadu.
 * 3. Dynamic Transactional Data Engine: Integrasi data transaksional multi-layanan (tiket aktif, riwayat kursus, pesanan e-product, sisa kuota live).
 * 4. Hybrid Generation Engine dengan Human/CS Escalation:
 *    - Primary Engine: LLM Generative (Google Gemini 1.5/2.0 Flash) via SSE Streaming
 *    - Local Hybrid Fallback Engine: Zero-downtime semantic matcher dari MySQL
 *    - Fallback Policy: Jika query terlalu kompleks, sengketa transaksi, atau di luar domain, eskalasikan langsung ke Customer Service resmi.
 */
class EventAssistantController extends Controller
{
    /**
     * Jawaban LLM yang lebih pendek dari ini dianggap terpotong (mis. Gemini berhenti setelah 1 token: "Halo").
     * Ditemukan saat evaluasi: pengguna hanya menerima "Halo". Jawaban seperti itu dilanjutkan oleh mesin lokal.
     */
    private const MIN_ANSWER_CHARS = 8;

    /** Batas tunggu kata pertama per model (detik); normalnya Gemini Flash mulai menjawab dalam 1–5 detik. */
    private const FIRST_TOKEN_TIMEOUT = 12.0;

    /** Batas total seluruh percobaan Gemini (detik) sebelum mesin lokal mengambil alih. */
    private const GEMINI_BUDGET = 30.0;

    public function __construct(
        private AssistantSettings $settings,
        private KnowledgeBase $knowledge,
        private TransactionLookup $transactions,
        private LocalIntentEngine $local,
        private PromptBuilder $prompts,
        private GeminiClient $gemini,
        private PromptGuard $guard,
        private QueryRouter $router,
        private DeterministicResponder $responder,
    ) {
    }

    /**
     * Jawaban baku untuk permintaan yang diblokir penjaga prompt injection.
     * LLM TIDAK dipanggil sama sekali (tanpa biaya token, tanpa risiko). Kejadian dicatat untuk ditinjau admin.
     */
    private function blockedResponse(Request $request, string $message, $user, string $label, float $startedAt)
    {
        $logEnabled = (bool) $this->settings->all()['log_conversations'];
        $messageId = (string) \Illuminate\Support\Str::uuid();
        $sessionId = $request->input('session_id');
        $ip = $request->ip();
        $reply = $this->guard->refusalMessage();

        \Illuminate\Support\Facades\Log::notice('AI assistant: permintaan diblokir (prompt injection)', [
            'pattern' => $label, 'user_id' => $user?->id, 'ip' => $ip,
        ]);

        return response()->stream(function () use ($logEnabled, $messageId, $reply, $user, $sessionId, $ip, $message, $label, $startedAt) {
            echo ":" . str_repeat(" ", 2048) . "\n\n";
            if ($logEnabled) {
                echo "data: " . json_encode(['message_id' => $messageId]) . "\n\n";
            }
            echo "data: " . json_encode(['chunk' => $reply], JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
            echo "data: [DONE]\n\n";
            SseOutput::flush();

            if ($logEnabled) {
                $this->logChat([
                    'uuid'            => $messageId,
                    'user_id'         => $user?->id,
                    'session_id'      => $sessionId,
                    'message'         => $message,
                    'response'        => $reply,
                    'engine'          => 'blocked',
                    'fallback_reason' => 'injection:' . $label,
                    'latency_ms'      => (int) round((microtime(true) - $startedAt) * 1000),
                    'rag_docs'        => 0,
                    'has_transaction' => false,
                    'ip_address'      => $ip,
                ]);
            }
        }, 200, [
            'Cache-Control'     => 'no-cache',
            'Content-Type'      => 'text/event-stream',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'keep-alive',
        ]);
    }

    public function chat(Request $request)
    {
        $startedAt = microtime(true);

        // KILL SWITCH: admin dapat menonaktifkan chatbot secara menyeluruh (AI Assistant > Pengaturan).
        // Dicek paling awal & di sisi server, jadi tetap berlaku walau widget di browser belum ter-refresh.
        if (!$this->settings->all()['enabled']) {
            return response()->json([
                'success' => false,
                'code'    => 'assistant_disabled',
                'message' => 'Asisten AI sedang dinonaktifkan.',
            ], 503);
        }

        $request->validate([
            'message'           => 'required|string|max:2000',
            'session_id'        => 'nullable|string|max:100',
            'history'           => 'nullable|array|max:10',
            'history.*.role'    => 'nullable|string|in:user,model,assistant',
            'history.*.content' => 'nullable|string|max:2000',
        ]);

        $message = trim($request->input('message'));

        // 1. Resolve User jika request membawa Bearer Token (dengan Token Expiry Check)
        $user = $this->resolveUser($request);

        // Mode khusus member: tamu (belum login) tidak boleh memakai chatbot.
        if (!$user && !$this->settings->all()['allow_guests']) {
            return response()->json([
                'success' => false,
                'code'    => 'login_required',
                'message' => 'Silakan login untuk menggunakan asisten AI.',
            ], 401);
        }

        // Penjaga prompt injection: pesan DAN riwayat kiriman klien diperiksa SEBELUM LLM dipanggil.
        // Riwayat dianggap tidak tepercaya (klien bisa memalsukan giliran "model"), jadi yang dipakai selanjutnya
        // adalah riwayat yang sudah dibersihkan.
        $inspection = $this->guard->inspectHistory((array) $request->input('history', []));
        $history = $inspection['history'];
        $injection = $this->guard->detectInjection($message) ?? $inspection['blocked'];
        if ($injection) {
            return $this->blockedResponse($request, $message, $user, $injection, $startedAt);
        }

        // ROUTING TIGA TINGKAT (prinsip "keraguan naik ke LLM"):
        //   A = dijawab tanpa LLM (data langsung dari DB + templat) · B = LLM konteks kecil · C = LLM konteks penuh.
        // Kegagalan router TIDAK boleh mengganggu chat: jatuh ke tingkat C (perilaku semula).
        try {
            $decision = $this->router->route($message, $user, $history);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('EventAssistant: router gagal, memakai tingkat C: ' . $e->getMessage());
            $decision = RouteDecision::full('router_error');
        }

        if ($decision->tier === RouteDecision::TIER_A) {
            $ruleError = false;
            try {
                $chunks = $this->responder->respond($decision, $message, $user);
            } catch (\Throwable $e) {
                // Database gagal saat menyusun jawaban: jawab jujur ("tidak dapat memeriksa"), jangan mengarang. LLM pun tak punya datanya.
                \Illuminate\Support\Facades\Log::error('EventAssistant: jawaban tingkat A gagal (DB): ' . $e->getMessage());
                $chunks = $this->local->unavailable('data yang Anda minta');
                $ruleError = true;
            }

            if ($chunks !== null) {
                return $this->streamStatic($request, $message, $user, $chunks, $decision, $startedAt, $ruleError ? 'rule_db_error' : null);
            }
            // Responder ragu / tidak punya jawaban pasti → naik tingkat.
            $decision = $decision->escalated('responder_declined');
        }

        // Kegagalan pengambilan data (mis. DB timeout) TIDAK boleh diperlakukan sebagai "datanya kosong": itu membuat
        // bot menyatakan tiket/invoice yang sah "tidak ditemukan". Kegagalan dicatat sebagai status gangguan ($degraded)
        // dan disampaikan jujur kepada pengguna, baik di jalur Gemini maupun fallback.
        $degraded = ['lookup' => false, 'catalog' => false];
        $queriedData = ['ticket' => null, 'course_enrollment' => null, 'eproduct_purchase' => null];
        $transactionalContext = '';
        $ragContext = '';

        $compact = $decision->tier === RouteDecision::TIER_B;
        // Tingkat B non-tiket: konteks transaksi memang tidak dibutuhkan (hemat token & query).
        $needTx = !$compact || $decision->domain === 'ticket';

        if ($needTx) try {
            // 2. Ekstraksi Entitas Transaksional Dinamis (Ticket Code / Invoice Reference)
            // SECURITY: Pass $user agar query divalidasi kepemilikannya
            $queriedData = $this->transactions->extract($message, $user);
            $transactionalContext = $this->transactions->buildContext($user, $queriedData);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('EventAssistant: data transaksi gagal diambil: ' . $e->getMessage());
            $degraded['lookup'] = true;
            $queriedData = ['ticket' => null, 'course_enrollment' => null, 'eproduct_purchase' => null];
            $transactionalContext = '';
        }

        try {
            // 3. Konteks Multi-Domain Knowledge RAG
            //    Query retrieval = pesan sekarang + 2 pesan user terakhir (agar pertanyaan lanjutan tetap relevan)
            $recentUserTurns = collect($history)
                ->where('role', 'user')->pluck('content')->take(-2)->implode(' ');
            $ragQuery = $message . ' ' . $recentUserTurns;
            $ragContext = $compact
                ? $this->knowledge->domainContext((string) $decision->domain, $ragQuery)
                : $this->knowledge->buildContext($ragQuery);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('EventAssistant: katalog gagal diambil: ' . $e->getMessage());
            $degraded['catalog'] = true;
            $ragContext = '';
        }

        // 4. Konfigurasi Google Gemini (cukup via config/services.php, tanpa parsing .env manual)
        $geminiApiKey = config('services.gemini.api_key');
        $model = $this->gemini->resolveModel();

        $payload = null;
        if ($geminiApiKey) {
            $payload = $this->gemini->buildPayload(
                $compact
                    ? $this->prompts->buildCompact($ragContext, $transactionalContext, $user, $degraded)
                    : $this->prompts->build($ragContext, $transactionalContext, $user, $queriedData, $degraded),
                $history,
                $message,
                $model
            );
        }

        // 5. Streaming SSE: Gemini sebagai engine utama, Local Hybrid RAG sebagai fallback
        //    (fallback juga aktif jika Gemini error / tidak menghasilkan teks sama sekali).
        $ragDocs = $this->knowledge->lastRagDocs;
        $sessionId = $request->input('session_id');
        $ip = $request->ip();
        $messageId = (string) \Illuminate\Support\Str::uuid(); // ID publik jawaban ini (untuk tombol 👍/👎)
        $logEnabled = (bool) $this->settings->all()['log_conversations'];

        return response()->stream(function () use ($payload, $geminiApiKey, $model, $message, $user, $queriedData, $startedAt, $ragDocs, $sessionId, $ip, $messageId, $logEnabled, $degraded, $decision) {
            @set_time_limit(90);
            // Lanjutkan skrip walau browser memutus koneksi (tombol Stop / tab ditutup) agar log tetap tercatat;
            // pemanggilan Gemini sendiri dihentikan lewat connection_aborted() di callGeminiStream().
            ignore_user_abort(true);
            $debug = (bool) config('app.debug');

            echo ":" . str_repeat(" ", 2048) . "\n\n";
            // Tanpa log, feedback tidak punya tempat disimpan: jangan kirim message_id (tombol 👍/👎 tidak tampil).
            if ($logEnabled) {
                echo "data: " . json_encode(['message_id' => $messageId]) . "\n\n";
            }
            SseOutput::flush();

            $fullResponse = '';
            $firstTokenMs = null;
            $leaked = false;                       // true jika kode canary prompt sistem muncul di jawaban
            $canary = $this->guard->canary();
            $emit = function (string $text) use (&$fullResponse, &$firstTokenMs, &$leaked, $canary, $startedAt) {
                if ($leaked) {
                    return;
                }
                $firstTokenMs ??= (int) round((microtime(true) - $startedAt) * 1000);
                $fullResponse .= $text;

                // Canary muncul = model membocorkan prompt sistem: potong jawaban, jangan kirim potongan ini.
                if (str_contains($fullResponse, $canary)) {
                    $leaked = true;
                    $fullResponse = str_replace($canary, '[REDACTED]', $fullResponse);
                    echo "data: " . json_encode(['chunk' => "\n\n⚠️ Respons dihentikan demi keamanan."]) . "\n\n";
                    SseOutput::flush();
                    return;
                }

                // JSON_INVALID_UTF8_SUBSTITUTE: teks yang terpotong di tengah karakter UTF-8 tidak boleh membuat json_encode gagal
                // (hasilnya `data: ` kosong dan potongan jawaban hilang diam-diam).
                echo "data: " . json_encode(['chunk' => $text], JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
                SseOutput::flush();
            };

            $emitted = false;
            $truncated = false; // true jika LLM selesai tetapi jawabannya terlalu pendek untuk bermakna
            $aborted = false; // true jika klien memutus koneksi di tengah jawaban
            $result = null;
            $meta = ['gemini_key_present' => !empty($geminiApiKey), 'model' => $model];

            if ($payload) {
                $shouldStop = function () use (&$leaked) { return $leaked; };
                $chain = $this->gemini->modelChain($model);
                if (!$chain) {
                    \Illuminate\Support\Facades\Log::warning('Semua model Gemini sedang habis kuota/tidak tersedia; dijawab mesin lokal.');
                    $result = ['http_code' => 429, 'curl_err' => '', 'emitted' => false, 'aborted' => false,
                               'error_body' => 'semua model sedang ditandai tidak tersedia', 'finish_reason' => '',
                               'tokens_in' => null, 'tokens_out' => null];
                }

                // Pergantian model otomatis: kuota habis (429) atau model tidak tersedia (404) → model berikutnya,
                // dan model itu ditandai agar pertanyaan selanjutnya langsung memakai model yang masih bisa.
                // Batas waktu: kata pertama tiap model ≤ FIRST_TOKEN_TIMEOUT dtk, dan seluruh percobaan Gemini
                // ≤ GEMINI_BUDGET dtk; lewat dari itu mesin lokal yang menjawab (pengguna tidak menunggu lama).
                $deadline = microtime(true) + self::GEMINI_BUDGET;
                $attempt = function (array $p, string $m) use ($geminiApiKey, $emit, $shouldStop, $deadline) {
                    $wait = min(self::FIRST_TOKEN_TIMEOUT, max(1.0, $deadline - microtime(true)));

                    return $this->gemini->stream($p, $m, $geminiApiKey, $emit, $shouldStop, $wait);
                };

                foreach ($chain as $i => $candidate) {
                    if ($i > 0 && $deadline - microtime(true) < 3) {
                        \Illuminate\Support\Facades\Log::warning('Batas waktu Gemini habis; dijawab mesin lokal.');
                        break;
                    }
                    $model = $candidate;
                    $attemptPayload = $this->gemini->adaptPayload($payload, $candidate);
                    $result = $attempt($attemptPayload, $candidate);

                    // Gangguan sesaat di sisi Google (mis. 503 "model overloaded") sering pulih dalam hitungan detik:
                    // model pertama dicoba sekali lagi; bila masih gagal, beralih ke model berikutnya.
                    if ($i === 0 && !$result['emitted'] && !$result['aborted'] && in_array($result['http_code'], [500, 502, 503, 504], true)) {
                        \Illuminate\Support\Facades\Log::info("Gemini HTTP {$result['http_code']} ({$candidate}); mencoba ulang sekali.");
                        usleep(1_200_000);
                        $result = $attempt($attemptPayload, $candidate);
                    }

                    // Sudah menjawab / dihentikan: selesai. Selain itu (kuota, tidak tersedia, gangguan, lambat,
                    // atau ditolak) coba model berikutnya.
                    if ($result['emitted'] || $result['aborted']) {
                        if ($result['emitted']) {
                            $this->gemini->markHealthy($candidate);
                        }
                        break;
                    }

                    // Ditandai agar pertanyaan berikutnya langsung melewatinya: kuota habis (429), tidak tersedia (404),
                    // atau lambat/tidak merespons (0). 400 tidak ditandai: bisa karena isi permintaan, bukan modelnya.
                    // Galat jaringan server sendiri (http 0 tanpa first_token_timeout) tidak ditandai: bukan salah modelnya.
                    $slowModel = $result['http_code'] === 0 && $result['curl_err'] === 'first_token_timeout';
                    if ($slowModel || in_array($result['http_code'], [404, 429], true)) {
                        $this->gemini->markUnavailable($candidate, $result['http_code'], (string) $result['error_body']);
                    }
                    \Illuminate\Support\Facades\Log::warning("Model Gemini '{$candidate}' gagal (HTTP {$result['http_code']}"
                        . ($result['curl_err'] ? ", {$result['curl_err']}" : '') . '); beralih ke model berikutnya bila ada.');
                }

                $emitted = $result['emitted'] ?? false;
                $aborted = $result['aborted'] ?? false;
                $truncated = $emitted && !$aborted && !$leaked
                    && mb_strlen(trim($fullResponse)) < self::MIN_ANSWER_CHARS;
                if ($truncated) {
                    \Illuminate\Support\Facades\Log::warning("Jawaban Gemini terpotong (" . mb_strlen(trim($fullResponse)) . " karakter, finish: {$result['finish_reason']}, token keluar: " . ($result['tokens_out'] ?? '-') . '); dilanjutkan mesin lokal.');
                }
                $meta = array_merge($meta, [
                    'model'            => $model,
                    'gemini_http_code' => $result['http_code'],
                    'curl_err'         => $result['curl_err'],
                    'finish_reason'    => $result['finish_reason'],
                ]);

                if (!$emitted && !$aborted) {
                    \Illuminate\Support\Facades\Log::warning(
                        "Gemini tidak menghasilkan teks (HTTP {$result['http_code']}, model: {$model}, finish: {$result['finish_reason']}, curl: {$result['curl_err']}). Body: "
                        . substr($result['error_body'], 0, 500)
                    );
                }
            }

            // Kartu bergambar untuk item katalog yang ditautkan model. Datanya diambil ulang dari basis data
            // (hanya item terbit), jadi gambar/harga pada kartu tidak berasal dari teks model. Gagal = tanpa kartu.
            if ($emitted && !$truncated && !$aborted && !$leaked) {
                try {
                    $cards = app(\App\Services\Ai\CatalogCards::class)->forAnswer($fullResponse);
                } catch (\Throwable $e) {
                    $cards = [];
                    \Illuminate\Support\Facades\Log::warning('Kartu katalog gagal disusun: ' . $e->getMessage());
                }
                if ($cards) {
                    $emit("\n");
                    foreach ($cards as $card) {
                        $emit(\App\Services\Ai\CatalogCards::marker($card));
                    }
                }
            }

            if ($debug) {
                echo ": debug_status=" . json_encode($meta + ['engine' => $emitted ? 'gemini' : 'fallback', 'route' => $decision->tier, 'intent' => $decision->intent, 'confidence' => $decision->confidence]) . "\n\n";
                SseOutput::flush();
            }

            // Fallback ke Local Hybrid RAG Engine (zero-downtime, data realtime dari database)
            if ((!$emitted || $truncated) && !$aborted) {
                if ($truncated) {
                    $emit("\n\n"); // pisahkan potongan pendek dari jawaban lengkap
                }
                try {
                    $chunks = $this->local->respond($message, $user, $queriedData, $degraded);
                } catch (\Throwable $e) {
                    // Mesin fallback pun bisa gagal (mis. DB mati): tetap jawab jujur, jangan putus di tengah stream.
                    \Illuminate\Support\Facades\Log::error('Mesin fallback lokal gagal: ' . $e->getMessage());
                    $chunks = $this->local->unavailable('permintaan Anda');
                }
                foreach ($chunks as $chunk) {
                    $emit($chunk);
                    if (connection_aborted()) {
                        $aborted = true;
                        break;
                    }
                    usleep(20000);
                }
            }

            echo "data: [DONE]\n\n";
            SseOutput::flush();

            // Catat setelah stream selesai (tidak menunda user). Gagal log TIDAK boleh mengganggu chat.
            $fallbackReason = $truncated ? 'truncated_response' : null;
            if (!$emitted && !$aborted) {
                $fallbackReason = !$geminiApiKey ? 'no_api_key'
                    : (($result['curl_err'] ?? '') !== '' ? 'curl_error'
                    : (($result['http_code'] ?? 0) !== 200 ? 'http_' . ($result['http_code'] ?? 0) : 'empty_response'));
            }
            if ($logEnabled) $this->logChat([
                'uuid'            => $messageId,
                'user_id'         => $user?->id,
                'session_id'      => $sessionId,
                'message'         => $message,
                'response'        => mb_substr($fullResponse, 0, 8000),
                'engine'          => (($emitted && !$truncated) || ($aborted && $payload)) ? 'gemini' : 'fallback',
                'model'           => $payload ? $model : null,
                'http_code'       => $result['http_code'] ?? null,
                'finish_reason'   => $leaked ? 'prompt_leak' : ($aborted ? 'client_aborted' : (($result['finish_reason'] ?? '') ?: null)),
                'fallback_reason' => $leaked ? 'prompt_leak' : $fallbackReason,
                'latency_ms'      => (int) round((microtime(true) - $startedAt) * 1000),
                'first_token_ms'  => $firstTokenMs,
                'rag_docs'        => $ragDocs,
                'has_transaction' => !empty(array_filter($queriedData)),
                'ip_address'      => $ip,
                'route'           => $decision->tier,
                'intent'          => $decision->intent,
                'confidence'      => $decision->confidence,
                'tokens_in'       => $result['tokens_in'] ?? null,
                'tokens_out'      => $result['tokens_out'] ?? null,
            ]);
        }, 200, [
            'Cache-Control'     => 'no-cache',
            'Content-Type'      => 'text/event-stream',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'keep-alive',
        ]);
    }

    /**
     * Tingkat A: kirim jawaban yang sudah jadi (tanpa LLM) lewat format SSE yang sama dengan jalur LLM,
     * sehingga widget tidak perlu tahu bedanya. Dicatat sebagai engine 'rule' (tanpa token LLM).
     */
    private function streamStatic(Request $request, string $message, $user, array $chunks, RouteDecision $decision, float $startedAt, ?string $note = null)
    {
        $logEnabled = (bool) $this->settings->all()['log_conversations'];
        $messageId = (string) \Illuminate\Support\Str::uuid();
        $sessionId = $request->input('session_id');
        $ip = $request->ip();

        return response()->stream(function () use ($chunks, $decision, $message, $user, $startedAt, $note, $logEnabled, $messageId, $sessionId, $ip) {
            @set_time_limit(60);
            ignore_user_abort(true);

            echo ":" . str_repeat(" ", 2048) . "\n\n";
            if ($logEnabled) {
                echo "data: " . json_encode(['message_id' => $messageId]) . "\n\n";
            }
            SseOutput::flush();

            $full = '';
            $firstTokenMs = null;
            foreach ($chunks as $chunk) {
                $firstTokenMs ??= (int) round((microtime(true) - $startedAt) * 1000);
                $full .= $chunk;
                echo "data: " . json_encode(['chunk' => $chunk], JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
                SseOutput::flush();
                if (connection_aborted()) {
                    break;
                }
                usleep(15000); // ritme mengetik ringan agar terasa natural, bukan muncul sekaligus
            }

            echo "data: [DONE]\n\n";
            SseOutput::flush();

            if ($logEnabled) {
                $this->logChat([
                    'uuid'            => $messageId,
                    'user_id'         => $user?->id,
                    'session_id'      => $sessionId,
                    'message'         => $message,
                    'response'        => mb_substr($full, 0, 8000),
                    'engine'          => 'rule',
                    'fallback_reason' => $note,
                    'latency_ms'      => (int) round((microtime(true) - $startedAt) * 1000),
                    'first_token_ms'  => $firstTokenMs,
                    'rag_docs'        => 0,
                    'has_transaction' => in_array($decision->intent, ['ticket_lookup', 'my_transactions'], true) && (bool) $user,
                    'ip_address'      => $ip,
                    'route'           => $decision->tier,
                    'intent'          => $decision->intent,
                    'confidence'      => $decision->confidence,
                    'tokens_in'       => 0,
                    'tokens_out'      => 0,
                ]);
            }
        }, 200, [
            'Cache-Control'     => 'no-cache',
            'Content-Type'      => 'text/event-stream',
            'X-Accel-Buffering' => 'no',
            'Connection'        => 'keep-alive',
        ]);
    }

    /**
     * Konfigurasi PUBLIK untuk widget chatbot di frontend (tidak berisi data sensitif).
     */
    public function publicConfig()
    {
        $s = $this->settings->all();

        return response()->json([
            'success' => true,
            'data'    => [
                'enabled'         => (bool) $s['enabled'],
                'allow_guests'    => (bool) $s['allow_guests'],
                'bot_name'        => (string) $s['bot_name'],
                'welcome_message' => (string) $s['welcome_message'],
                'quick_chips'     => array_values((array) $s['quick_chips']),
                // Tautan WhatsApp CS (info publik): dipakai kartu CS di widget agar selalu mengikuti nomor di Pengaturan.
                'cs_whatsapp_url' => $this->settings->csWaUrl(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Simpan feedback 👍/👎 untuk satu jawaban chatbot.
     * message_id adalah UUID acak (tidak bisa ditebak) yang dikirim server di awal stream.
     */
    public function feedback(Request $request)
    {
        $data = $request->validate([
            'message_id' => 'required|uuid',
            'rating'     => 'required|in:up,down',
            'comment'    => 'nullable|string|max:500',
        ]);

        // Cek keberadaan baris secara terpisah: update() mengembalikan jumlah baris yang BERUBAH, sehingga
        // rating yang sama dikirim dua kali (klik ganda / retry) bernilai 0 dan salah dianggap "tidak ditemukan".
        $log = \App\Models\AiChatLog::where('uuid', $data['message_id'])->first();
        if (!$log) {
            return response()->json(['success' => false], 404);
        }

        $log->update([
            'feedback'         => $data['rating'] === 'up' ? 1 : -1,
            'feedback_comment' => $data['comment'] ?? null,
        ]);

        return response()->json(['success' => true]);
    }

    private function logChat(array $data): void
    {
        try {
            \App\Models\AiChatLog::create($data);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('AI chat log gagal disimpan: ' . $e->getMessage());
        }
    }

    /**
     * Resolve user dari Bearer token (opsional), lengkap dengan pengecekan kedaluwarsa.
     */
    private function resolveUser(Request $request)
    {
        $authHeader = $request->header('Authorization');
        if (!$authHeader || !str_starts_with($authHeader, 'Bearer ')) {
            return null;
        }

        $tokenModel = PersonalAccessToken::findToken(substr($authHeader, 7));
        if (!$tokenModel) {
            return null;
        }

        // SECURITY: Validasi masa berlaku token (Token Expiry Check)
        if ($tokenModel->expires_at && $tokenModel->expires_at->isPast()) {
            return null;
        }

        $expirationMinutes = config('sanctum.expiration');
        if ($expirationMinutes && $tokenModel->created_at->lte(now()->subMinutes($expirationMinutes))) {
            return null;
        }

        return $tokenModel->tokenable;
    }
}
