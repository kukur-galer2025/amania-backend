<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CourseCertificate;
use App\Services\CertificateService;
use Illuminate\Http\Request;

class CertificateController extends Controller
{
    /** Verifikasi keaslian sertifikat (publik, tujuan QR di sertifikat). */
    public function verify(string $code)
    {
        $data = CertificateService::lookup($code);

        return $data
            ? response()->json(['success' => true, 'data' => $data])
            : response()->json(['success' => false, 'message' => 'Nomor sertifikat tidak ditemukan.'], 404);
    }

    /** Sertifikat kursus milik user (untuk halaman Sertifikat). */
    public function myCourseCertificates(Request $request)
    {
        $data = CourseCertificate::with('course:id,title,slug,thumbnail')
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get()
            ->filter(fn ($c) => $c->course)
            ->map(fn ($c) => [
                'id'        => $c->id,
                'code'      => $c->certificate_code,
                'issued_at' => optional($c->issued_at ?? $c->created_at)->toIso8601String(),
                'course'    => $c->course->only(['title', 'slug', 'thumbnail']),
            ])
            ->values();

        return response()->json(['success' => true, 'data' => $data]);
    }
}
