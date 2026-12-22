<?php

namespace Database\Seeders;

use App\Models\Article;
use App\Models\ArticleCategory;
use App\Models\User;
use App\Support\ArticleTags;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 5 artikel awal Amania lengkap dengan gambar sampul, plus perapian tag
 * artikel lama (tag berupa kalimat panjang dibuang).
 *
 *   php artisan db:seed --class=ArtikelAmaniaSeeder --force
 *
 * Aman dijalankan ulang: artikel dikenali dari slug-nya dan diperbarui.
 */
class ArtikelAmaniaSeeder extends Seeder
{
    public function run(): void
    {
        $author = User::whereIn('role', ['superadmin', 'admin'])->orderByRaw("role = 'superadmin' desc")->orderBy('id')->first();
        if (!$author) {
            $this->command?->error('Tidak ada akun admin/superadmin untuk dijadikan penulis.');
            return;
        }

        $disk = Storage::disk('public');
        $disk->makeDirectory('articles');
        $items = require database_path('seeders/data/articles.php');

        foreach ($items as $item) {
            $category = ArticleCategory::where('name', $item['category'])->first()
                ?? ArticleCategory::firstOrCreate(['slug' => Str::slug($item['category'])], ['name' => $item['category']]);

            $existing = Article::where('slug', $item['slug'])->first();
            $oldImage = $existing?->image;
            $image = $this->storeCover($item['cover']) ?? $oldImage;

            $words = count(preg_split('/\s+/u', trim(strip_tags($item['content']))));
            $article = Article::updateOrCreate(
                ['slug' => $item['slug']],
                [
                    'title'               => $item['title'],
                    'article_category_id' => $category->id,
                    'image'               => $image,
                    'content'             => trim($item['content']),
                    'read_time'           => max(3, (int) round($words / 180)),
                    'is_published'        => true,
                    'user_id'             => $existing->user_id ?? $author->id,
                    'tags'                => ArticleTags::clean($item['tags']),
                ]
            );

            if ($oldImage && $oldImage !== $image && $disk->exists($oldImage)) {
                $disk->delete($oldImage);
            }

            $this->command?->info(($existing ? 'Diperbarui' : 'Dibuat') . ": {$article->title}");
        }

        // Rapikan tag artikel lama yang berisi kalimat, bukan kata kunci.
        $fixed = 0;
        Article::whereNotNull('tags')->get()->each(function (Article $a) use (&$fixed) {
            $clean = ArticleTags::repair($a->tags ?? []);
            if ($clean !== array_values($a->tags ?? [])) {
                $a->tags = $clean;
                $a->save();
                $fixed++;
            }
        });
        $this->command?->info("Tag artikel lama dirapikan: {$fixed} artikel.");
    }

    private function storeCover(string $file): ?string
    {
        $source = database_path('seeders/assets/articles/' . $file);
        if (!is_file($source)) {
            $this->command?->warn("Gambar sampul tidak ditemukan: {$file}");
            return null;
        }

        $base = 'articles/' . pathinfo($file, PATHINFO_FILENAME) . '-' . Str::random(6);
        $disk = Storage::disk('public');

        // Seperti unggahan admin: lebar maks. 1200px, format WebP.
        if (function_exists('imagewebp') && ($img = @imagecreatefromjpeg($source))) {
            $scaled = imagesx($img) > 1200 ? imagescale($img, 1200, -1, IMG_BICUBIC) : $img;
            ob_start();
            imagewebp($scaled, null, 82);
            $bytes = ob_get_clean();
            if ($scaled !== $img) imagedestroy($scaled);
            imagedestroy($img);
            if ($bytes) {
                $disk->put($base . '.webp', $bytes);
                return $base . '.webp';
            }
        }

        $disk->put($base . '.jpg', file_get_contents($source));
        return $base . '.jpg';
    }
}
