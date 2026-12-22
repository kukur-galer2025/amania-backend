<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Advertisement extends Model
{
    use HasFactory;

    /**
     * Slot iklan yang tersedia di halaman member → format ukurannya.
     * Harus sama dengan frontend/app/components/ads/slots.ts.
     *  - banner : 1600×400 (4:1), versi ponsel opsional 800×400 (2:1)
     *  - kotak  : tegak, 800×1000 (4:5) atau poster A4
     */
    public const SLOTS = [
        'beranda_sorotan' => 'kotak',
        'beranda_atas'   => 'banner',
        'beranda_tengah' => 'banner',
        'event_daftar'   => 'banner',
        'event_detail'   => 'banner',
        'kursus_daftar'  => 'banner',
        'kursus_detail'  => 'banner',
        'eproduk_daftar' => 'banner',
        'artikel_daftar' => 'kotak',
        'artikel_baca'   => 'banner',
        'artikel_samping' => 'kotak',
        'promo'          => 'banner',
    ];

    /** Kunci lama (sebelum ada slot) yang masih mungkin dikirim klien lama. */
    public const LEGACY = [
        'beranda'  => 'beranda_tengah',
        'webinar'  => 'event_daftar',
        'course'   => 'kursus_daftar',
        'eproduct' => 'eproduk_daftar',
        'article'  => 'artikel_baca',
    ];

    protected $fillable = [
        'placement',
        'title',
        'image_path',
        'image_mobile_path',
        'url',
        'is_active',
        'order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'placement' => 'array',
    ];
}
