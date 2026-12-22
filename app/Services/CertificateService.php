<?php

namespace App\Services;

use App\Models\CourseCertificate;
use App\Models\CourseLesson;
use App\Models\Registration;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Str;

/**
 * Sertifikat otomatis Amania (event & kursus).
 *
 * Setiap sertifikat punya nomor unik dan QR yang mengarah ke halaman
 * verifikasi publik (FRONTEND_URL/verifikasi/?kode=...), sehingga keasliannya
 * bisa dicek siapa saja tanpa login.
 */
class CertificateService
{
    /** Status sertifikat event untuk satu pendaftaran. */
    public const READY = 'ready';
    public const LOCKED = 'locked';     // tiket Basic, sertifikat khusus Premium
    public const WAITING = 'waiting';   // event belum selesai
    public const PENDING = 'pending';   // pembayaran belum diverifikasi

    public static function eventEndsAt(Registration $registration): ?Carbon
    {
        $event = $registration->event;
        if (!$event) return null;
        if ($event->end_time) return Carbon::parse($event->end_time);
        return $event->start_time ? Carbon::parse($event->start_time)->addHours(2) : null;
    }

    public static function eventStatus(Registration $registration): string
    {
        if ($registration->status !== 'verified') return self::PENDING;

        $event = $registration->event;
        if ($event && $event->certificate_tier === 'premium' && !in_array($registration->tier, ['premium', 'vip'], true)) {
            return self::LOCKED;
        }

        $ends = self::eventEndsAt($registration);
        if (!$ends || now()->lt($ends)) return self::WAITING;

        return self::READY;
    }

    /** Beri nomor sertifikat pada pendaftaran (sekali saja). */
    public static function ensureEventCode(Registration $registration): Registration
    {
        if ($registration->certificate_code) return $registration;

        do {
            $code = 'AMN-E' . now()->format('y') . '-' . strtoupper(Str::random(6));
        } while (Registration::where('certificate_code', $code)->exists());

        $registration->forceFill([
            'certificate_code'      => $code,
            'certificate_issued_at' => now(),
        ])->save();

        return $registration;
    }

    public static function verifyUrl(string $code): string
    {
        $base = rtrim(env('FRONTEND_URL', 'https://amania.id'), '/');
        return $base . '/verifikasi/?kode=' . urlencode($code);
    }

    /** QR (PNG data URI) yang bisa langsung dipakai di <img> DomPDF. */
    public static function qrDataUri(string $text): string
    {
        $options = new QROptions([
            'outputType'   => QROutputInterface::GDIMAGE_PNG,
            'scale'        => 8,
            'quietzoneSize' => 1,
            'outputBase64' => true,
        ]);
        return (new QRCode($options))->render($text);
    }

    public static function logoDataUri(): ?string
    {
        $path = resource_path('pdf/logo-amania.png');
        return is_file($path) ? 'data:image/png;base64,' . base64_encode(file_get_contents($path)) : null;
    }

    /** Nama di sertifikat: nama yang diisi saat mendaftar (bisa memuat gelar), lalu nama akun. */
    public static function recipientName(Registration $registration): string
    {
        return trim($registration->name ?: ($registration->user->name ?? 'Peserta'));
    }

    public static function eventPdf(Registration $registration)
    {
        $registration = self::ensureEventCode($registration);
        $event = $registration->event;
        $start = $event->start_time ? Carbon::parse($event->start_time) : null;
        $premium = in_array($registration->tier, ['premium', 'vip'], true);

        return self::render([
            'kind'        => 'Sertifikat Peserta',
            'heading'     => 'Sertifikat',
            'intro'       => 'Diberikan kepada',
            'name'        => self::recipientName($registration),
            'role'        => 'atas partisipasinya sebagai peserta' . ($premium ? ' (kelas Premium)' : '') . ' dalam',
            'title'       => $event->title,
            'details'     => array_values(array_filter([
                $start ? $start->locale('id')->translatedFormat('l, j F Y') : null,
                $event->venue ?: 'Online',
                $event->organizer->name ?? null ? 'Penyelenggara: ' . $event->organizer->name : null,
            ])),
            'issued_at'   => $registration->certificate_issued_at ?? now(),
            'code'        => $registration->certificate_code,
        ]);
    }

    public static function coursePdf(CourseCertificate $certificate)
    {
        $course = $certificate->course;
        $minutes = (int) CourseLesson::whereHas('section', fn ($q) => $q->where('course_id', $course->id))->sum('duration_minutes');
        $duration = $minutes >= 60 ? floor($minutes / 60) . ' jam ' . ($minutes % 60 ? ($minutes % 60) . ' menit' : '') : $minutes . ' menit';

        return self::render([
            'kind'      => 'Sertifikat Penyelesaian',
            'heading'   => 'Sertifikat',
            'intro'     => 'Diberikan kepada',
            'name'      => trim($certificate->user->name ?? 'Peserta'),
            'role'      => 'yang telah menyelesaikan seluruh materi kursus online',
            'title'     => $course->title,
            'details'   => array_values(array_filter([
                $minutes ? 'Durasi belajar ' . trim($duration) : null,
                $course->instructor->name ?? null ? 'Instruktur: ' . $course->instructor->name : null,
            ])),
            'issued_at' => $certificate->issued_at ?? $certificate->created_at ?? now(),
            'code'      => $certificate->certificate_code,
        ]);
    }

    private static function render(array $data)
    {
        $data['issued_label'] = Carbon::parse($data['issued_at'])->locale('id')->translatedFormat('j F Y');
        $data['verify_url'] = self::verifyUrl($data['code']);
        $data['verify_label'] = preg_replace('#^https?://#', '', rtrim(env('FRONTEND_URL', 'https://amania.id'), '/')) . '/verifikasi';
        $data['qr'] = self::qrDataUri($data['verify_url']);
        $data['logo'] = self::logoDataUri();

        return Pdf::loadView('pdf.sertifikat', $data)
            ->setOption('isFontSubsettingEnabled', true)
            ->setPaper('a4', 'landscape');
    }

    /**
     * Cari sertifikat dari nomornya (untuk halaman verifikasi publik).
     * Hanya data yang memang tercetak di sertifikat yang dikembalikan.
     */
    public static function lookup(string $code): ?array
    {
        $code = strtoupper(trim($code));
        if ($code === '' || strlen($code) > 60) return null;

        $reg = Registration::with(['event.organizer', 'user'])->where('certificate_code', $code)->first();
        if ($reg && $reg->event) {
            $start = $reg->event->start_time ? Carbon::parse($reg->event->start_time) : null;
            return [
                'code'       => $reg->certificate_code,
                'type'       => 'event',
                'type_label' => 'Sertifikat peserta webinar',
                'name'       => self::recipientName($reg),
                'title'      => $reg->event->title,
                'date'       => $start?->toIso8601String(),
                'venue'      => $reg->event->venue ?: 'Online',
                'organizer'  => $reg->event->organizer->name ?? null,
                'tier'       => in_array($reg->tier, ['premium', 'vip'], true) ? 'Premium' : 'Basic',
                'issued_at'  => optional($reg->certificate_issued_at)->toIso8601String(),
                'url'        => '/events/' . $reg->event->slug,
            ];
        }

        $cert = CourseCertificate::with(['course.instructor', 'user'])->where('certificate_code', $code)->first();
        if ($cert && $cert->course) {
            return [
                'code'       => $cert->certificate_code,
                'type'       => 'course',
                'type_label' => 'Sertifikat penyelesaian kursus',
                'name'       => trim($cert->user->name ?? 'Peserta'),
                'title'      => $cert->course->title,
                'date'       => optional($cert->issued_at ?? $cert->created_at)->toIso8601String(),
                'venue'      => 'Kursus online',
                'organizer'  => $cert->course->instructor->name ?? null,
                'tier'       => null,
                'issued_at'  => optional($cert->issued_at ?? $cert->created_at)->toIso8601String(),
                'url'        => '/courses/' . $cert->course->slug,
            ];
        }

        return null;
    }
}
