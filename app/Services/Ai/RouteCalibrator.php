<?php

namespace App\Services\Ai;

use App\Models\AiChatLog;
use Illuminate\Support\Facades\Cache;

/**
 * Kalibrasi adaptif ambang routing per-intent, dipelajari dari perilaku pengguna sebenarnya.
 *
 * Sinyal ketidakpuasan pada jawaban Tingkat A (tanpa LLM):
 *   - pengguna menekan 👎, atau
 *   - pengguna mengulang pertanyaan yang hampir sama di sesi yang sama dalam waktu singkat (jawaban dianggap tidak menjawab).
 *
 * Aturan keselamatan (inti rancangan):
 *   - Kalibrasi HANYA MENAIKKAN ambang suatu intent (lebih hati-hati), tidak pernah menurunkannya di bawah ambang admin.
 *     Jadi prinsip "keraguan naik ke LLM" tidak pernah dilemahkan oleh pembelajaran.
 *   - Butuh sampel minimum sebelum bertindak (tidak bereaksi pada 1–2 keluhan).
 *   - Kenaikan dibatasi (MAX_BOOST) dan hasilnya dapat diaudit admin per intent.
 */
class RouteCalibrator
{
    public const MIN_SAMPLES = 10;     // jawaban Tingkat A per intent sebelum dinilai
    public const TOLERANCE   = 0.10;   // laju ketidakpuasan yang masih dianggap wajar
    public const MAX_BOOST   = 0.12;   // kenaikan ambang maksimum per intent
    private const WINDOW_DAYS = 30;
    private const MAX_ROWS    = 3000;
    private const REPHRASE_SECONDS = 120;
    private const REPHRASE_SIMILARITY = 0.6;
    private const CACHE_KEY = 'ai_assistant:route_calibration:v1';
    private const CACHE_TTL = 600;

    public function __construct(private AssistantSettings $settings)
    {
    }

    public function enabled(): bool
    {
        return !empty($this->settings->all()['adaptive_routing']);
    }

    /** Tambahan ambang (>= 0) untuk intent ini. 0 bila kalibrasi mati, data kurang, atau error. */
    public function boostFor(string $intent): float
    {
        if (!$this->enabled()) {
            return 0.0;
        }
        try {
            return (float) ($this->report()[$intent]['boost'] ?? 0.0);
        } catch (\Throwable $e) {
            return 0.0; // gagal membaca log tidak boleh mengganggu chat; perilaku dasar tetap aman
        }
    }

    /**
     * Laporan per intent: jumlah jawaban A, jumlah tidak puas (👎 + ulang), laju, dan kenaikan ambang.
     *
     * @return array<string, array{answered:int, bad:int, thumbs_down:int, rephrased:int, rate:float, boost:float}>
     */
    public function report(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => $this->compute());
    }

    public static function boostForRate(int $answered, float $rate): float
    {
        if ($answered < self::MIN_SAMPLES || $rate <= self::TOLERANCE) {
            return 0.0;
        }

        // Setengah dari kelebihan laju di atas toleransi, dibulatkan 0,01 dan dibatasi.
        return round(min(self::MAX_BOOST, max(0.01, ($rate - self::TOLERANCE) * 0.5)), 2);
    }

    private function compute(): array
    {
        $since = now()->subDays(self::WINDOW_DAYS);
        $rows = AiChatLog::where('route', 'A')->where('engine', 'rule')->whereNotNull('intent')
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')->limit(self::MAX_ROWS)
            ->get(['id', 'session_id', 'user_id', 'intent', 'message', 'feedback', 'created_at']);

        if ($rows->isEmpty()) {
            return [];
        }

        // Pesan berikutnya pada sesi yang sama (untuk deteksi pertanyaan diulang).
        $sessions = $rows->pluck('session_id')->filter()->unique()->values();
        $next = [];
        foreach ($sessions->chunk(500) as $chunk) {
            $later = AiChatLog::whereIn('session_id', $chunk->all())->where('created_at', '>=', $since)
                ->orderBy('id')->get(['id', 'session_id', 'user_id', 'message', 'created_at']);
            foreach ($later->groupBy('session_id') as $sid => $list) {
                $next[$sid] = $list->values();
            }
        }

        $stats = [];
        foreach ($rows as $row) {
            $s = &$stats[$row->intent];
            $s ??= ['answered' => 0, 'bad' => 0, 'thumbs_down' => 0, 'rephrased' => 0];
            $s['answered']++;

            $down = (int) $row->feedback === -1;
            $again = $row->session_id && $this->wasRepeated($row, $next[$row->session_id] ?? collect());
            $s['thumbs_down'] += $down ? 1 : 0;
            $s['rephrased'] += $again ? 1 : 0;
            $s['bad'] += ($down || $again) ? 1 : 0;
            unset($s);
        }

        foreach ($stats as $intent => &$s) {
            $s['rate'] = $s['answered'] ? round($s['bad'] / $s['answered'], 3) : 0.0;
            $s['boost'] = self::boostForRate($s['answered'], $s['rate']);
        }
        unset($s);
        ksort($stats);

        return $stats;
    }

    private function wasRepeated($row, $sessionLogs): bool
    {
        foreach ($sessionLogs as $later) {
            if ($later->id <= $row->id) {
                continue;
            }
            if ($later->created_at->diffInSeconds($row->created_at, true) > self::REPHRASE_SECONDS) {
                return false; // log berurutan; selebihnya pasti lebih jauh
            }

            return self::similarity((string) $row->message, (string) $later->message) >= self::REPHRASE_SIMILARITY;
        }

        return false;
    }

    /** Kemiripan kata (Jaccard) antar dua pesan. */
    public static function similarity(string $a, string $b): float
    {
        $tok = fn (string $t) => array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($t), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn ($w) => mb_strlen($w) >= 3
        )));
        $x = $tok($a);
        $y = $tok($b);
        if (!$x || !$y) {
            return 0.0;
        }
        $inter = count(array_intersect($x, $y));

        return $inter / count(array_unique(array_merge($x, $y)));
    }
}
