<?php

namespace App\Console\Commands;

use App\Mail\CourseReminderMail;
use App\Services\Recommend\Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Pengingat kursus terbengkalai.
 *
 * Peserta yang belum menyelesaikan kursus dan tidak aktif akan diingatkan bertahap:
 *   pengingat ke-1 setelah 3 hari tidak aktif, ke-2 setelah 10 hari, ke-3 setelah 30 hari — lalu berhenti.
 * Begitu peserta kembali belajar, hitungan direset. Jeda antar-pengingat minimal 5 hari.
 */
class RemindInactiveLearners extends Command
{
    protected $signature = 'courses:remind-inactive
        {--dry-run : Tampilkan siapa yang akan diingatkan tanpa mengirim email}
        {--limit=200 : Maksimal email per sekali jalan}
        {--user= : Hanya untuk satu user id (uji coba)}
        {--force : Abaikan jadwal tahap (uji coba, wajib bersama --user)}';

    protected $description = 'Kirim email pengingat ke peserta kursus yang lama tidak melanjutkan belajar';

    /** Hari tidak aktif untuk pengingat ke-1, ke-2, ke-3. */
    public const STAGES = [3, 10, 30];
    private const MIN_GAP_DAYS = 5;
    private const MAX_IDLE_DAYS = 180;   // terlalu lama tidak aktif: tidak diganggu lagi

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));
        $onlyUser = $this->option('user') ? (int) $this->option('user') : null;
        $force = (bool) $this->option('force') && $onlyUser;
        $now = Carbon::now();
        $frontend = rtrim((string) env('FRONTEND_URL', config('app.url')), '/');

        $enrollments = DB::table('course_enrollments as e')
            ->join('users as u', 'u.id', '=', 'e.user_id')
            ->join('courses as c', 'c.id', '=', 'e.course_id')
            ->whereIn('e.status', Catalog::PAID)
            ->where('c.is_published', true)
            ->whereNotNull('u.email')
            ->where(fn ($q) => $q->whereNull('u.course_reminders_opt_out')->orWhere('u.course_reminders_opt_out', false))
            ->when($onlyUser, fn ($q) => $q->where('e.user_id', $onlyUser))
            ->orderBy('e.id')
            ->get(['e.id', 'e.user_id', 'e.course_id', 'e.created_at', 'e.last_reminded_at', 'e.reminder_count',
                'u.name', 'u.email', 'c.title', 'c.slug']);

        // Satu peserta bisa terdaftar ganda di kursus yang sama: cukup satu pengingat.
        $seen = [];
        $sent = 0;
        $rows = [];

        foreach ($enrollments as $en) {
            $pair = $en->user_id . ':' . $en->course_id;
            if (isset($seen[$pair])) continue;
            $seen[$pair] = true;

            $lessons = DB::table('course_lessons as l')
                ->join('course_sections as s', 's.id', '=', 'l.course_section_id')
                ->where('s.course_id', $en->course_id)
                ->orderBy('s.order')->orderBy('s.id')->orderBy('l.order')->orderBy('l.id')
                ->get(['l.id', 'l.title']);
            $total = $lessons->count();
            if ($total === 0) continue;

            $progress = DB::table('course_lesson_progress')
                ->where('user_id', $en->user_id)
                ->whereIn('course_lesson_id', $lessons->pluck('id'))
                ->get(['course_lesson_id', 'is_completed', 'updated_at']);
            $doneIds = $progress->where('is_completed', true)->pluck('course_lesson_id')->flip();
            $completed = $doneIds->count();
            if ($completed >= $total) continue; // sudah selesai

            $lastActivity = Carbon::parse($progress->max('updated_at') ?? $en->created_at);
            $count = (int) $en->reminder_count;
            $lastReminded = $en->last_reminded_at ? Carbon::parse($en->last_reminded_at) : null;

            // Kembali belajar setelah diingatkan → mulai siklus baru.
            if ($lastReminded && $lastActivity->gt($lastReminded) && $count > 0) {
                $count = 0;
                if (!$dry) DB::table('course_enrollments')->where('id', $en->id)->update(['reminder_count' => 0]);
            }

            $idle = (int) floor($lastActivity->diffInDays($now));
            if (!$force) {
                if ($count >= count(self::STAGES)) continue;
                if ($idle < self::STAGES[$count] || $idle > self::MAX_IDLE_DAYS) continue;
                if ($lastReminded && $lastReminded->gt($now->copy()->subDays(self::MIN_GAP_DAYS))) continue;
            }

            $next = $lessons->first(fn ($l) => !isset($doneIds[$l->id]));
            $payload = [
                'name' => $en->name ?: 'Peserta',
                'course_title' => $en->title,
                'completed' => $completed,
                'total' => $total,
                'percent' => (int) round($completed / $total * 100),
                'next_lesson' => $next?->title,
                'learn_url' => "{$frontend}/learn/{$en->slug}",
                'unsubscribe_url' => URL::signedRoute('reminders.unsubscribe', ['user' => $en->user_id]),
            ];
            $rows[] = [$en->email, mb_strimwidth($en->title, 0, 40, '…'), "{$completed}/{$total}", "{$idle} hari", 'ke-' . ($count + 1)];

            if ($dry) continue;

            try {
                Mail::to($en->email)->send(new CourseReminderMail($payload));
                DB::table('course_enrollments')->where('id', $en->id)->update([
                    'last_reminded_at' => $now, 'reminder_count' => $count + 1,
                ]);
                $sent++;
            } catch (\Throwable $e) {
                Log::warning("Pengingat kursus gagal ({$en->email}): " . $e->getMessage());
                $this->warn("Gagal: {$en->email}");
            }

            if ($sent >= $limit) break;
        }

        if ($rows) $this->table(['Email', 'Kursus', 'Selesai', 'Tidak aktif', 'Pengingat'], $rows);
        $this->info($dry
            ? count($rows) . ' peserta akan diingatkan (dry-run, tidak ada email terkirim).'
            : "{$sent} email pengingat terkirim.");

        return self::SUCCESS;
    }
}
