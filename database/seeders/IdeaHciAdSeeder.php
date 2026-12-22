<?php

namespace Database\Seeders;

use App\Helpers\ImageHelper;
use App\Models\Advertisement;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Memasang poster "Call for Papers IDEA HCI 2027" di slot Sorotan Beranda.
 *
 * Jalankan:  php artisan db:seed --class=IdeaHciAdSeeder --force
 *
 * Aman dijalankan berulang: bila iklannya sudah ada, gambar & datanya diperbarui
 * (tidak membuat iklan ganda). Setelah itu iklan bisa diubah/dinonaktifkan
 * lewat Admin → Kelola Iklan.
 */
class IdeaHciAdSeeder extends Seeder
{
    private const URL = 'https://ideahci.org';

    public function run(): void
    {
        $source = database_path('seeders/assets/idea-hci-2027.jpg');
        if (!is_file($source)) {
            $this->command?->error("File poster tidak ditemukan: {$source}");
            return;
        }

        // Salin poster ke storage publik, lalu kompres ke WebP (sama seperti unggahan admin).
        $disk = Storage::disk('public');
        $disk->makeDirectory('advertisements');
        $relative = 'advertisements/idea-hci-2027-' . time() . '.jpg';
        $disk->put($relative, file_get_contents($source));
        $relative = ImageHelper::compressExisting($relative, 2000, 2000, 82) ?? $relative;

        $ad = Advertisement::where('url', self::URL)->first();
        $oldImage = $ad?->image_path;

        $ad = Advertisement::updateOrCreate(
            ['url' => self::URL],
            [
                'title'             => 'Call for Papers IDEA HCI 2027',
                'placement'         => ['beranda_sorotan'],
                'image_path'        => $relative,
                'image_mobile_path' => null,
                'is_active'         => true,
                'order'             => 0,
            ]
        );

        // Hapus gambar lama bila iklan ini sudah pernah di-seed sebelumnya.
        if ($oldImage && $oldImage !== $relative && $disk->exists($oldImage)) {
            $disk->delete($oldImage);
        }

        $this->command?->info("Iklan #{$ad->id} \"{$ad->title}\" aktif di Sorotan Beranda ({$relative}).");
    }
}
