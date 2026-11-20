<?php

namespace App\Services\Ai;

use Illuminate\Support\Carbon;

/**
 * Status jadwal webinar terhadap waktu SEKARANG: akan datang, sedang berlangsung, atau selesai.
 *
 * Satu sumber kebenaran untuk chatbot (konteks Gemini DAN mesin fallback lokal), supaya bot tidak pernah
 * menawarkan webinar yang sudah lewat. Selaras dengan halaman katalog: kartu "Selesai" memakai `end_time`.
 */
class EventSchedule
{
    public const UPCOMING = 'upcoming';
    public const ONGOING  = 'ongoing';
    public const FINISHED = 'finished';

    /** Durasi anggapan bila event tidak punya jam selesai. */
    private const DEFAULT_DURATION_HOURS = 3;

    public static function status(?Carbon $start, ?Carbon $end, ?Carbon $now = null): string
    {
        $now ??= now();

        if (!$start) {
            return self::UPCOMING; // jadwal belum ditentukan (TBA) = belum berlangsung
        }
        if ($start->gt($now)) {
            return self::UPCOMING;
        }

        $end ??= $start->copy()->addHours(self::DEFAULT_DURATION_HOURS);

        return $end->gte($now) ? self::ONGOING : self::FINISHED;
    }

    /** Label tegas untuk dibaca model dan pengguna. */
    public static function label(string $status): string
    {
        return match ($status) {
            self::UPCOMING => 'AKAN DATANG',
            self::ONGOING  => 'SEDANG BERLANGSUNG',
            default        => 'SELESAI (pendaftaran ditutup)',
        };
    }

    /**
     * Teks sisa kuota yang SAMA untuk konteks Gemini dan mesin fallback (sebelumnya default-nya berbeda: 999 vs 100).
     * Kuota null = tanpa batas.
     */
    public static function quotaText(?int $quota, int $registered): string
    {
        if ($quota === null) {
            return 'tanpa batas kuota';
        }

        return max(0, $quota - $registered) . " slot (dari total {$quota})";
    }

    /** Tanggal berbahasa Indonesia, mis. "15 Oktober 2026, 19:30". */
    public static function format(Carbon $date, bool $withTime = true): string
    {
        return $date->copy()->locale('id')->translatedFormat($withTime ? 'd F Y, H:i' : 'd F Y');
    }
}
