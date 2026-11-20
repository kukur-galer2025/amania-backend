<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Pengaturan Amania Digital Assistant yang dikelola superadmin.
 *
 * Pemakaian:  AiSetting::current()['enabled']
 * Jika tabel belum dimigrasi / error DB, otomatis memakai defaults() sehingga chatbot tidak ikut rusak.
 */
class AiSetting extends Model
{
    protected $fillable = ['key', 'value'];

    private const CACHE_KEY = 'ai_assistant:settings:v1';

    /**
     * Daftar model CADANGAN, dipakai hanya bila daftar asli dari Google tidak bisa diambil
     * (API key belum diatur / jaringan gagal). Daftar utama diambil dinamis oleh
     * GeminiClient::availableModels() karena model Google sering dipensiunkan.
     */
    public const MODELS = [
        'gemini-2.5-flash' => 'Gemini 2.5 Flash',
        'gemini-2.5-pro'   => 'Gemini 2.5 Pro',
    ];

    /** Tombol pertanyaan cepat bawaan (sama dengan yang sebelumnya hard-coded di frontend). */
    public const DEFAULT_QUICK_CHIPS = [
        ['icon' => '🎟️', 'label' => 'Cek Tiket & Transaksi', 'query' => 'Cek status tiket dan transaksi saya'],
        ['icon' => '📅', 'label' => 'Webinar & Seminar',     'query' => 'Tunjukkan jadwal webinar dan seminar daring yang tersedia'],
        ['icon' => '📦', 'label' => 'Modul E-Products',      'query' => 'Rekomendasikan modul e-product premium yang ada'],
        ['icon' => '🎓', 'label' => 'Kursus Pelatihan',      'query' => 'Rekomendasikan kursus online pelatihan digital yang tersedia'],
        ['icon' => '⚡', 'label' => 'Sisa Kuota Kursi',      'query' => 'Berapa sisa kuota kursi webinar yang masih tersedia?'],
        ['icon' => '💬', 'label' => 'Hubungi CS Support',    'query' => 'Saya ingin menghubungi Customer Service untuk bantuan khusus'],
    ];

    public static function defaults(): array
    {
        return [
            // Umum
            'enabled'               => true,
            'allow_guests'          => true,
            'bot_name'              => 'Amania Digital AI',
            'welcome_message'       => '',      // kosong = sapaan bawaan; mendukung placeholder {name}
            'quick_chips'           => self::DEFAULT_QUICK_CHIPS, // tombol pertanyaan cepat di awal chat (maks. 8)
            // Routing tiga tingkat (A: tanpa LLM · B: LLM konteks kecil · C: LLM konteks penuh)
            'smart_routing'         => true,    // false = selalu tingkat C (pembanding "selalu LLM" untuk evaluasi)
            'routing_threshold'     => 0.85,    // keyakinan minimum agar dijawab TANPA LLM; makin tinggi makin hati-hati
            'semantic_retrieval'    => true,    // retrieval hibrida: kata kunci + embedding (turun ke kata kunci bila indeks/API tidak tersedia)
            'adaptive_routing'      => true,    // ambang per-intent otomatis NAIK bila jawaban tanpa LLM sering tidak memuaskan (tidak pernah turun)
            // Perilaku AI
            'model'                 => 'gemini-2.5-flash', // default sebenarnya mengikuti GEMINI_MODEL di .env (lihat current())
            'temperature'           => 0.4,
            'max_output_tokens'     => 2048,
            'extra_instructions'    => '',
            // Customer Service
            'cs_phone'              => '+62 898-5477-864',
            'cs_hours'              => '08.00 – 21.00 WIB',
            // Keamanan & privasi
            'rate_limit_per_minute' => 20,
            'log_conversations'     => true,
            'log_retention_days'    => 90,      // 0 = simpan selamanya
            // Jejak audit (diisi otomatis saat status aktif/nonaktif berubah)
            'status_changed_at'     => null,
            'status_changed_by'     => null,
        ];
    }

    /** Semua pengaturan (default + nilai tersimpan), di-cache. */
    public static function current(): array
    {
        $failClosed = false;

        try {
            $stored = Cache::remember(self::CACHE_KEY, 3600, fn () => static::query()
                ->pluck('value', 'key')
                ->map(fn ($v) => json_decode((string) $v, true))
                ->all());
        } catch (\Throwable $e) {
            $stored = [];

            if (!self::isMissingTable($e)) {
                // Gagal membaca pengaturan karena sebab lain (DB/cache bermasalah). JANGAN diam-diam menghidupkan kembali
                // chatbot yang dimatikan admin atau mengaktifkan lagi pencatatan yang dimatikan: gagal ke posisi aman.
                // (Tabel belum dimigrasi dikecualikan: chatbot tetap berjalan dengan nilai bawaan, seperti sebelumnya.)
                \Illuminate\Support\Facades\Log::error('AiSetting::current() gagal membaca pengaturan; chatbot dinonaktifkan sementara: ' . $e->getMessage());
                $failClosed = true;
            }
        }

        $defaults = self::defaults();
        // Belum pernah diatur admin → ikuti GEMINI_MODEL di .env agar perilaku lama tidak berubah.
        $defaults['model'] = config('services.gemini.model') ?: $defaults['model'];

        $merged = array_merge($defaults, array_intersect_key($stored, $defaults));

        if ($failClosed) {
            $merged['enabled'] = false;
            $merged['log_conversations'] = false;
        }

        return $merged;
    }

    /** True bila error berarti tabel/relasi belum ada (migration belum dijalankan), bukan gangguan sesaat. */
    private static function isMissingTable(\Throwable $e): bool
    {
        if (!$e instanceof \Illuminate\Database\QueryException) {
            return false;
        }

        return in_array((string) $e->getCode(), ['42S02', '42P01'], true)
            || (bool) preg_match("/doesn't exist|no such table|Base table or view not found|does not exist/i", $e->getMessage());
    }

    /** Simpan sebagian pengaturan lalu segarkan cache. */
    public static function put(array $values): void
    {
        $allowed = array_intersect_key($values, self::defaults());
        foreach ($allowed as $key => $value) {
            static::updateOrCreate(['key' => $key], ['value' => json_encode($value)]);
        }
        Cache::forget(self::CACHE_KEY);
    }
}
