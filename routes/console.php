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

// Membutuhkan cron server: * * * * * php /path/to/artisan schedule:run
Schedule::command('ai:prune-logs')->daily();
// Indeks vektor retriever semantik: hanya potongan yang berubah yang di-embed ulang (murah bila tidak ada perubahan).
Schedule::command('ai:index-embeddings')->everyTenMinutes()->withoutOverlapping();
