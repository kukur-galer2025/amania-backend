<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Iklan kini ditempatkan per "slot" (posisi tertentu di halaman, dengan ukuran baku),
 * bukan lagi per halaman. Kolom placement tetap dipakai, isinya kunci slot.
 * Tambahan: gambar khusus ponsel (opsional) untuk format banner lebar.
 */
return new class extends Migration
{
    /** Kunci lama (per halaman) → slot baru pada posisi yang sama seperti sebelumnya. */
    private const LEGACY = [
        'beranda'  => 'beranda_tengah',
        'webinar'  => 'event_daftar',
        'course'   => 'kursus_daftar',
        'eproduct' => 'eproduk_daftar',
        'article'  => 'artikel_baca',
    ];

    public function up(): void
    {
        Schema::table('advertisements', function (Blueprint $table) {
            $table->string('image_mobile_path')->nullable()->after('image_path');
        });

        foreach (DB::table('advertisements')->get(['id', 'placement']) as $ad) {
            $old = json_decode($ad->placement ?? '[]', true);
            if (!is_array($old)) $old = [$ad->placement];
            $new = [];
            foreach ($old as $p) $new[] = self::LEGACY[$p] ?? $p;
            // Sebelumnya halaman Promo menampilkan semua iklan aktif.
            $new[] = 'promo';
            DB::table('advertisements')->where('id', $ad->id)->update(['placement' => json_encode(array_values(array_unique($new)))]);
        }
    }

    public function down(): void
    {
        $reverse = array_flip(self::LEGACY);
        foreach (DB::table('advertisements')->get(['id', 'placement']) as $ad) {
            $cur = json_decode($ad->placement ?? '[]', true) ?: [];
            $old = array_values(array_unique(array_filter(array_map(fn ($p) => $reverse[$p] ?? null, $cur))));
            DB::table('advertisements')->where('id', $ad->id)->update(['placement' => json_encode($old ?: ['beranda'])]);
        }

        Schema::table('advertisements', function (Blueprint $table) {
            $table->dropColumn('image_mobile_path');
        });
    }
};
