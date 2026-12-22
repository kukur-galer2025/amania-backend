<?php

use App\Models\AiChatLog;
use App\Models\AiSetting;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hapus log chatbot yang melewati masa retensi (AI Assistant > Pengaturan > Keamanan & Privasi).
Artisan::command('ai:prune-logs', function () {
    $days = (int) (AiSetting::current()['log_retention_days'] ?? 0);

    if ($days <= 0) {
        $this->info('Retensi log = selamanya (0). Tidak ada yang dihapus.');
        return;
    }

    $deleted = AiChatLog::where('created_at', '<', now()->subDays($days))->delete();
    $this->info("Log chatbot lebih dari {$days} hari dihapus: {$deleted} baris.");
})->purpose('Hapus log percakapan chatbot yang melewati masa retensi');

// Cari & tes semua model Gemini yang ditawarkan Google untuk API key ini; yang bisa dipakai otomatis menjadi
// model cadangan saat kuota model utama habis (tanpa admin menekan Tes Koneksi satu per satu).
Artisan::command('ai:discover-models', function (\App\Services\Ai\GeminiClient $gemini) {
    $result = $gemini->discoverModels();
    if (!$result) {
        $this->warn('GEMINI_API_KEY belum diatur; tidak ada model yang dites.');
        return;
    }
    foreach ($result as $model => $status) {
        $this->line(str_pad($model, 40) . match ($status) {
            'ok' => 'OK - bisa dipakai', 'quota' => 'KUOTA HABIS - tetap jadi cadangan',
            'skipped' => 'DILEWATI - sedang habis kuota', default => 'GAGAL - tidak dipakai',
        });
    }
    $this->info('Urutan pergantian saat ini: ' . implode(' -> ', $gemini->modelChain($gemini->resolveModel())));
})->purpose('Cari dan tes otomatis model Gemini yang bisa menjadi cadangan');

// Membutuhkan cron server: * * * * * php /path/to/artisan schedule:run
Schedule::command('ai:prune-logs')->daily();
// Indeks vektor retriever semantik: hanya potongan yang berubah yang di-embed ulang (murah bila tidak ada perubahan).
Schedule::command('ai:index-embeddings')->everyTenMinutes()->withoutOverlapping();
// Setelah kuota harian Google direset (± 14.00/15.00 WIB), agar tes tidak gagal karena kuota hari sebelumnya.
Schedule::command('ai:discover-models')->dailyAt('16:00')->timezone('Asia/Jakarta')->withoutOverlapping();
// Rekomendasi "Sering dibeli bersama" (Apriori) + skor popularitas berpeluruhan waktu.
Schedule::command('recommend:build')->hourly()->withoutOverlapping();
// Pengingat kursus terbengkalai (tahap 3/10/30 hari tidak aktif).
Schedule::command('courses:remind-inactive')->dailyAt('09:00')->timezone('Asia/Jakarta')->withoutOverlapping();
