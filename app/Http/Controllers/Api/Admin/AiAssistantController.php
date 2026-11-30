<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiChatLog;
use App\Models\AiKnowledgeItem;
use App\Models\AiSetting;
use App\Services\Ai\GeminiClient;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pengelolaan Amania Digital Assistant oleh admin:
 *  - CRUD basis pengetahuan (FAQ / kebijakan / alur layanan)
 *  - Statistik performa & daftar "celah" (pertanyaan yang gagal dijawab AI atau diberi 👎)
 */
class AiAssistantController extends Controller
{
    // ───────────── BASIS PENGETAHUAN ─────────────

    public function knowledgeIndex()
    {
        return response()->json([
            'success' => true,
            'data'    => AiKnowledgeItem::orderBy('category')->orderBy('title')->get(),
        ]);
    }

    public function knowledgeStore(Request $request)
    {
        $item = AiKnowledgeItem::create($this->validated($request));

        return response()->json(['success' => true, 'message' => 'Pengetahuan berhasil ditambahkan.', 'data' => $item], 201);
    }

    public function knowledgeUpdate(Request $request, $id)
    {
        $item = AiKnowledgeItem::findOrFail($id);
        $item->update($this->validated($request));

        return response()->json(['success' => true, 'message' => 'Pengetahuan berhasil diperbarui.', 'data' => $item]);
    }

    public function knowledgeDestroy($id)
    {
        AiKnowledgeItem::findOrFail($id)->delete();

        return response()->json(['success' => true, 'message' => 'Pengetahuan berhasil dihapus.']);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'title'     => 'required|string|max:255',
            'category'  => 'required|string|max:60',
            'content'   => 'required|string|max:3000',
            'keywords'  => 'nullable|string|max:255',
            'is_pinned' => 'boolean',
            'is_active' => 'boolean',
        ]);
    }

    // ───────────── PENGATURAN ─────────────

    public function settings(GeminiClient $gemini)
    {
        $current = AiSetting::current();
        $models = $gemini->availableModels();
        // Model yang sedang dipakai harus selalu muncul di pilihan (mis. dari .env), walau tidak ada di daftar Google.
        $models += [$current['model'] => $current['model']];

        return response()->json([
            'success' => true,
            'data'    => $current,
            'models'  => $models,
            // Status Tes Koneksi terakhir per model (ok | quota | failed); model tanpa entri = belum dites.
            'model_status' => (object) array_intersect_key($gemini->testStatuses(), $models),
            // Pergantian model otomatis: urutan yang akan dicoba sekarang + model yang sedang dilewati (kuota habis dsb.).
            'model_chain'       => $gemini->modelChain($gemini->resolveModel()),
            'models_discovered_at' => $gemini->lastDiscoveryAt(),
            'model_unavailable' => (object) $gemini->unavailableModels(array_unique(array_merge(
                array_keys($models), GeminiClient::FALLBACK_MODELS
            ))),
        ]);
    }

    /**
     * Tes koneksi: pastikan model + API key benar-benar bisa dipakai SEBELUM admin menyimpannya.
     * (Daftar model dari Google tidak menjamin model bisa dipakai, mis. "no longer available to new users".)
     */
    public function testModel(Request $request, GeminiClient $gemini)
    {
        $data = $request->validate(['model' => ['required', 'string', 'max:80', 'regex:/^gemini-[a-z0-9.\-]+$/']]);

        $result = $gemini->testModel($data['model']);

        return response()->json(['success' => $result['ok'], 'model' => $data['model']] + $result);
    }

    /**
     * Update sebagian/seluruh pengaturan. Field yang tidak dikirim tidak berubah,
     * sehingga tombol ON/OFF cukup mengirim {"enabled": false}.
     */
    public function updateSettings(Request $request, GeminiClient $gemini)
    {
        // Daftar model dari Google hanya dibutuhkan bila 'model' ikut dikirim (mis. ON/OFF tidak perlu menunggu Google).
        $allowedModels = $request->has('model')
            ? array_keys($gemini->availableModels() + [AiSetting::current()['model'] => true])
            : [];

        $data = $request->validate([
            'enabled'               => 'sometimes|boolean',
            'allow_guests'          => 'sometimes|boolean',
            'bot_name'              => 'sometimes|required|string|max:40',
            'welcome_message'       => 'sometimes|nullable|string|max:1500',
            'quick_chips'           => 'sometimes|array|max:8',
            'quick_chips.*.icon'    => 'nullable|string|max:8',
            'quick_chips.*.label'   => 'required|string|max:30',
            'quick_chips.*.query'   => 'required|string|max:300',
            'model'                 => ['sometimes', Rule::in($allowedModels)],
            'smart_routing'         => 'sometimes|boolean',
            'routing_threshold'     => 'sometimes|numeric|between:0.5,0.99',
            'adaptive_routing'      => 'sometimes|boolean',
            'semantic_retrieval'    => 'sometimes|boolean',
            'temperature'           => 'sometimes|numeric|between:0,1',
            'max_output_tokens'     => 'sometimes|integer|between:512,8192',
            'extra_instructions'    => 'sometimes|nullable|string|max:1500',
            'cs_phone'              => ['sometimes', 'required', 'string', 'max:25', 'regex:/^\+?[0-9][0-9 \-]{6,22}$/'],
            'cs_hours'              => 'sometimes|required|string|max:60',
            'rate_limit_per_minute' => 'sometimes|integer|between:5,120',
            'log_conversations'     => 'sometimes|boolean',
            'log_retention_days'    => 'sometimes|integer|between:0,3650',
        ]);

        // Teks opsional yang dikosongkan dikirim sebagai null oleh Laravel; simpan sebagai string kosong.
        foreach (['welcome_message', 'extra_instructions'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = (string) ($data[$k] ?? '');
            }
        }

        // Tombol cepat: rapikan struktur (urutan kunci, spasi) dan beri ikon bawaan bila kosong.
        if (array_key_exists('quick_chips', $data)) {
            $data['quick_chips'] = array_values(array_map(fn ($c) => [
                'icon'  => trim((string) ($c['icon'] ?? '')) ?: '💬',
                'label' => trim($c['label']),
                'query' => trim($c['query']),
            ], $data['quick_chips']));
        }

        // Jejak audit: catat siapa & kapan terakhir mengubah status aktif/nonaktif.
        $current = AiSetting::current();
        if (array_key_exists('enabled', $data) && (bool) $data['enabled'] !== (bool) $current['enabled']) {
            $data['status_changed_at'] = now()->toIso8601String();
            $data['status_changed_by'] = $request->user()?->name;
        }

        AiSetting::put($data);

        return response()->json([
            'success' => true,
            'message' => 'Pengaturan berhasil disimpan.',
            'data'    => AiSetting::current(),
        ]);
    }

    // ───────────── STATISTIK & CELAH ─────────────

    /**
     * Ringkasan routing tiga tingkat: sebaran rute, rata-rata token ASLI (usageMetadata Gemini) per rute,
     * dan ESTIMASI token yang dihemat dibanding baseline "selalu LLM".
     */
    private function embeddingStatus(): array
    {
        try {
            return app(\App\Services\Ai\SemanticRetriever::class)->status() + ['enabled' => (bool) AiSetting::current()['semantic_retrieval']];
        } catch (\Throwable $e) {
            return ['chunks' => 0, 'documents' => 0, 'available' => false, 'enabled' => false, 'error' => true];
        }
    }

    private function routingStats(\Closure $base): array
    {
        $counts = $base()->whereNotNull('route')->selectRaw('route, COUNT(*) as total')->groupBy('route')->pluck('total', 'route');
        $a = (int) ($counts['A'] ?? 0);
        $b = (int) ($counts['B'] ?? 0);
        $c = (int) ($counts['C'] ?? 0);
        $routed = $a + $b + $c;

        $avg = function (string $route) use ($base) {
            $q = $base()->where('route', $route)->where('engine', 'gemini')->whereNotNull('tokens_in');

            return [
                'requests'   => (clone $q)->count(),
                'avg_in'     => (int) round((clone $q)->avg('tokens_in') ?? 0),
                'avg_out'    => (int) round((clone $q)->avg('tokens_out') ?? 0),
                'total_in'   => (int) (clone $q)->sum('tokens_in'),
                'total_out'  => (int) (clone $q)->sum('tokens_out'),
            ];
        };
        $tb = $avg('B');
        $tc = $avg('C');

        // Estimasi: tiap jawaban A seharusnya memakai rata-rata token permintaan C; tiap jawaban B hemat selisih token masuk B vs C.
        // Hanya dihitung bila ada data pembanding nyata (tidak mengarang angka).
        $perFull = $tc['requests'] > 0 ? $tc['avg_in'] + $tc['avg_out'] : 0;
        $saved = $a * $perFull + ($tb['requests'] > 0 && $tc['requests'] > 0 ? $b * max(0, $tc['avg_in'] - $tb['avg_in']) : 0);

        $byIntent = $base()->whereNotNull('intent')->selectRaw('route, intent, COUNT(*) as total')
            ->groupBy('route', 'intent')->orderByDesc('total')->limit(12)->get();

        return [
            'routed'                => $routed,
            'a'                     => $a,
            'b'                     => $b,
            'c'                     => $c,
            'a_percent'             => $routed ? round($a / $routed * 100, 1) : 0,
            'b_percent'             => $routed ? round($b / $routed * 100, 1) : 0,
            'c_percent'             => $routed ? round($c / $routed * 100, 1) : 0,
            'tokens_b'              => $tb,
            'tokens_c'              => $tc,
            'estimated_tokens_saved' => (int) $saved,
            'top_intents'           => $byIntent,
            'calibration'           => app(\App\Services\Ai\RouteCalibrator::class)->report(true),
            'adaptive_enabled'      => app(\App\Services\Ai\RouteCalibrator::class)->enabled(),
        ];
    }

    /** Indeks ulang vektor sekarang (mis. setelah mengubah banyak FAQ), tanpa menunggu jadwal 10 menit. */
    public function reindexEmbeddings(\App\Services\Ai\EmbeddingIndexer $indexer)
    {
        if (!app(\App\Services\Ai\EmbeddingClient::class)->isAvailable()) {
            return response()->json(['success' => false, 'message' => 'API key Gemini belum diatur, indeks tidak dapat dibuat.'], 422);
        }
        $result = $indexer->sync();
        $pending = $result['remaining'] > 0
            ? " {$result['remaining']} potongan menunggu dan dilanjutkan otomatis oleh jadwal 10 menit."
            : '';

        return response()->json([
            'success' => $result['error'] === null,
            'message' => $result['error'] === null
                ? "Indeks diperbarui: {$result['embedded']} potongan di-embed, {$result['unchanged']} tidak berubah, {$result['deleted']} dihapus." . $pending
                : "Sebagian gagal ({$result['embedded']} potongan tersimpan): " . $result['error'],
            'data'    => ['result' => $result, 'status' => app(\App\Services\Ai\SemanticRetriever::class)->status()],
        ], $result['error'] === null ? 200 : 502);
    }

    public function stats(Request $request)
    {
        $days  = max(1, min(365, (int) $request->query('days', 30)));
        $since = now()->subDays($days);
        $base  = fn () => AiChatLog::where('created_at', '>=', $since);

        // "Diblokir" = permintaan yang ditolak penjaga prompt injection (LLM tidak dipanggil): tidak dihitung
        // sebagai fallback maupun ke rata-rata latensi, karena bukan masalah kualitas/ketersediaan AI.
        $total    = $base()->count();
        $blocked  = $base()->where('engine', 'blocked')->count();
        $rule     = $base()->where('engine', 'rule')->count();   // dijawab tanpa LLM (Tingkat A)
        // Persentase fallback dihitung terhadap permintaan yang BENAR-BENAR memakai LLM (jawaban aturan tidak mengencerkan angka ini).
        $answered = $total - $blocked - $rule;
        $fallback = $base()->where('engine', 'fallback')->count();
        // Latensi/token-pertama dihitung untuk jalur LLM/fallback saja; jawaban aturan dilaporkan terpisah.
        $served   = fn () => $base()->whereIn('engine', ['gemini', 'fallback']);

        $gaps = $base()
            ->where(fn ($q) => $q->where('engine', 'fallback')->orWhere('feedback', -1))
            ->latest('id')
            ->limit(50)
            ->get(['id', 'message', 'engine', 'fallback_reason', 'feedback', 'feedback_comment', 'created_at']);

        // Kejadian keamanan: permintaan diblokir + jawaban yang dipotong karena prompt bocor (canary).
        $securityEvents = $base()
            ->where(fn ($q) => $q->where('engine', 'blocked')->orWhere('fallback_reason', 'prompt_leak'))
            ->latest('id')
            ->limit(20)
            ->get(['id', 'message', 'engine', 'fallback_reason', 'created_at']);

        return response()->json([
            'success' => true,
            'data'    => [
                'days'                => $days,
                'total'               => $total,
                'gemini'              => $base()->where('engine', 'gemini')->count(),
                'fallback'            => $fallback,
                'blocked'             => $blocked,
                'fallback_percent'    => $answered ? round($fallback / $answered * 100, 1) : 0,
                'avg_latency_ms'      => (int) round($served()->avg('latency_ms') ?? 0),
                'avg_first_token_ms'  => (int) round($served()->whereNotNull('first_token_ms')->avg('first_token_ms') ?? 0),
                'rule'                => $rule,
                'avg_latency_rule_ms' => (int) round($base()->where('engine', 'rule')->avg('latency_ms') ?? 0),
                'routing'             => $this->routingStats($base),
                'embedding'           => $this->embeddingStatus(),
                'thumbs_up'           => $base()->where('feedback', 1)->count(),
                'thumbs_down'         => $base()->where('feedback', -1)->count(),
                'fallback_reasons'    => $base()->where('engine', 'fallback')->whereNotNull('fallback_reason')
                    ->selectRaw('fallback_reason, COUNT(*) as total')
                    ->groupBy('fallback_reason')->orderByDesc('total')->pluck('total', 'fallback_reason'),
                'gaps'                => $gaps,
                'security_events'     => $securityEvents,
            ],
        ]);
    }
}
