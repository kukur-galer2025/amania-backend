<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EProduct;
use App\Models\EProductPurchase;
use App\Models\EProductOrderItem; // 🔥 WAJIB DI-IMPORT
use App\Models\EProductReview;
use Illuminate\Http\Request;

class EProductController extends Controller
{
    public function index(Request $request)
    {
        $query = EProduct::where('is_published', true)
            ->with(['author:id,name,avatar,role', 'category:id,name']) 
            ->withAvg('reviews', 'rating')
            ->withCount('reviews')
            ->latest();

        $products = $query->get();
        $user = auth('sanctum')->user();

        if ($user) {
            // 🔥 TARIK DATA KEPEMILIKAN DARI TABEL ORDER ITEMS (DETAIL) 🔥
            $purchasedProductIds = EProductOrderItem::whereHas('purchase', function($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->whereIn('status', ['PAID', 'success', 'SETTLED']);
                })
                ->pluck('e_product_id')
                ->toArray();

            $products->map(function ($product) use ($purchasedProductIds) {
                $product->is_purchased = in_array($product->id, $purchasedProductIds);
                return $product;
            });
        } else {
            $products->map(function ($product) {
                $product->is_purchased = false;
                return $product;
            });
        }

        \App\Services\Recommend\Popularity::attach($products, 'eproduct');

        return response()->json([
            'success' => true,
            'data' => $products
        ]);
    }

    public function show($slug)
    {
        $product = EProduct::where('slug', $slug)
            ->where('is_published', true)
            ->with(['author:id,name,avatar,role', 'reviews.user:id,name,avatar', 'category:id,name'])
            ->withCount('materials')
            ->withAvg('reviews', 'rating')
            ->withCount('reviews')
            ->first();

        if (!$product) {
            return response()->json(['success' => false, 'message' => 'Produk tidak ditemukan.'], 404);
        }

        $user = auth('sanctum')->user();
        if ($user) {
            // 🔥 CEK KEPEMILIKAN MENGGUNAKAN RELASI ITEMS 🔥
            $isPurchased = EProductPurchase::where('user_id', $user->id)
                ->whereHas('items', function($q) use ($product) {
                    $q->where('e_product_id', $product->id);
                })
                ->whereIn('status', ['PAID', 'success', 'SETTLED'])
                ->exists();
                
            $product->is_purchased = $isPurchased;
        } else {
            $product->is_purchased = false;
        }

        \App\Services\Recommend\Popularity::recordView('eproduct', $product->id, request());

        return response()->json([
            'success' => true,
            'data' => $product
        ]);
    }

    public function submitReview(Request $request, $id)
    {
        $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'review' => 'nullable|string|max:1000'
        ]);

        $user = $request->user();

        // 🔥 CEK KEPEMILIKAN MENGGUNAKAN RELASI ITEMS 🔥
        $hasPurchased = EProductPurchase::where('user_id', $user->id)
            ->whereHas('items', function($q) use ($id) {
                $q->where('e_product_id', $id);
            })
            ->whereIn('status', ['PAID', 'success', 'SETTLED'])
            ->exists();

        if (!$hasPurchased) {
            return response()->json([
                'success' => false, 
                'message' => 'Kamu harus membeli dan menyelesaikan pembayaran produk ini terlebih dahulu untuk memberikan ulasan.'
            ], 403);
        }

        $review = EProductReview::updateOrCreate(
            [
                'e_product_id' => $id,
                'user_id' => $user->id
            ],
            [
                'rating' => $request->rating,
                'review' => $request->review
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Terima kasih! Ulasan kamu berhasil disimpan.',
            'data' => $review
        ]);
    }

    public function myProducts(Request $request)
    {
        // 🔥 AMBIL DATA DARI TABEL ORDER ITEMS KARENA STRUKTUR LAMA SUDAH DIUBAH 🔥
        $orderItems = EProductOrderItem::with([
                'product.category:id,name',
                'product.author:id,name,avatar,role', 
                'product.materials'
            ])
            ->whereHas('purchase', function($q) use ($request) {
                $q->where('user_id', $request->user()->id)
                  ->whereIn('status', ['PAID', 'success', 'SETTLED']);
            })
            ->latest()
            ->get();

        // Rekonstruksi struktur data agar frontend tidak error/blank
        $formattedPurchases = $orderItems->map(function($item) {
            return [
                'id'         => $item->e_product_purchase_id,
                'created_at' => $item->created_at,
                'product'    => $this->hideMaterialPaths($item->product)
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $formattedPurchases
        ]);
    }

    public function myTransactions(Request $request)
    {
        // 🔥 UPDATE RELASI: Ambil Invoice beserta daftar items (produk-produk di dalamnya) 🔥
        $transactions = EProductPurchase::with([
                'items.product', 
                'items.product.author:id,name,avatar,role', 
                'items.product.category:id,name'
            ])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'data' => $transactions
        ]);
    }

    public function myProductDetail(Request $request, $slug)
    {
        // 🔥 CARI PRODUK DI TABEL ORDER ITEMS YANG INVOICENYA LUNAS 🔥
        $orderItem = EProductOrderItem::with([
                'product.category:id,name',
                'product.author:id,name,avatar,role',
                'product.materials'
            ])
            ->whereHas('purchase', function($q) use ($request) {
                $q->where('user_id', $request->user()->id)
                  ->whereIn('status', ['PAID', 'success', 'SETTLED']);
            })
            ->whereHas('product', function ($query) use ($slug) {
                $query->where('slug', $slug);
            })
            ->first();

        if (!$orderItem || !$orderItem->product) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Anda belum memiliki produk ini.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $this->hideMaterialPaths($orderItem->product)
        ]);
    }

    public const PREVIEW_PAGES = 10;

    /** Materi PDF pertama dari produk yang dipublikasikan (sumber pratinjau). */
    private function previewSource(string $slug): ?array
    {
        $product = EProduct::where('slug', $slug)->where('is_published', true)->first();
        if (!$product) return null;

        $material = \App\Models\EProductMaterial::where('e_product_id', $product->id)
            ->where('file_path', 'like', '%.pdf')
            ->orderBy('id')
            ->first();
        if (!$material) return null;

        $path = storage_path('app/public/' . $material->file_path);
        if (!is_file($path)) return null;

        return [$product, $material, $path];
    }

    /**
     * Info pratinjau gratis (halaman 1–10 dari materi PDF pertama).
     */
    public function previewInfo($slug)
    {
        $src = $this->previewSource($slug);
        $preview = $src ? \App\Services\PdfWatermark::preview($src[2], self::PREVIEW_PAGES, 'm' . $src[1]->id) : null;

        if (!$preview) {
            return response()->json(['success' => true, 'data' => ['available' => false]]);
        }

        return response()->json(['success' => true, 'data' => [
            'available' => true,
            'pages'     => $preview['pages'],
            'total'     => $preview['total'],
            'title'     => $src[1]->title,
            'url'       => url("/api/e-products/{$slug}/preview.pdf"),
        ]]);
    }

    /** Berkas pratinjau (hanya halaman awal, bukan berkas lengkap). */
    public function previewFile($slug)
    {
        $src = $this->previewSource($slug);
        $preview = $src ? \App\Services\PdfWatermark::preview($src[2], self::PREVIEW_PAGES, 'm' . $src[1]->id) : null;
        if (!$preview) abort(404);

        return response()->file($preview['path'], [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="pratinjau.pdf"',
            'Cache-Control'       => 'public, max-age=600',
        ]);
    }

    /** Sembunyikan lokasi berkas mentah dari pembeli; frontend cukup tahu ekstensinya. */
    private function hideMaterialPaths($product)
    {
        if (!$product || !$product->relationLoaded('materials')) return $product;
        $product->materials->each(function ($m) {
            $m->setAttribute('file_ext', $m->file_path ? strtolower(pathinfo($m->file_path, PATHINFO_EXTENSION)) : null);
            $m->makeHidden(['file_path', 'video_path']);
        });
        return $product;
    }

    /** Pembelian lunas milik user yang memuat produk dari materi ini. */
    private function paidPurchaseFor(int $userId, \App\Models\EProductMaterial $material): ?EProductPurchase
    {
        return EProductPurchase::where('user_id', $userId)
            ->whereHas('items', fn ($q) => $q->where('e_product_id', $material->e_product_id))
            ->whereIn('status', ['PAID', 'success', 'SETTLED'])
            ->latest()
            ->first();
    }

    /** Tanda tangan link unduhan: terikat ke materi + akun pembeli, berlaku 5–10 menit. */
    private function downloadSignature($id, int $userId, int $window): string
    {
        return hash_hmac('sha256', $id . '|' . $userId . '|' . $window, config('app.key'));
    }

    /**
     * Link unduhan sementara. Frontend memanggil ini dulu, lalu membuka link-nya.
     */
    public function getDownloadUrl(Request $request, $id)
    {
        $material = \App\Models\EProductMaterial::findOrFail($id);
        $user = $request->user();

        if (!$this->paidPurchaseFor($user->id, $material)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Anda belum memiliki akses ke materi ini.'], 403);
        }

        $filePath = storage_path('app/public/' . $material->file_path);
        if (!$material->file_path || !file_exists($filePath)) {
            return response()->json(['success' => false, 'message' => 'File tidak ditemukan di server.'], 404);
        }

        $signature = $this->downloadSignature($id, $user->id, (int) floor(time() / 300));
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        return response()->json([
            'success'  => true,
            'url'      => url("/api/e-product-materials/{$id}/direct-download?u={$user->id}&signature={$signature}"),
            'filename' => $material->title . '.' . $ext,
        ]);
    }

    /**
     * Unduh lewat link bertanda tangan (tanpa header Authorization).
     * PDF diberi watermark identitas pembeli sebelum dikirim.
     */
    public function directDownload(Request $request, $id)
    {
        $signature = (string) $request->query('signature', '');
        $userId = (int) $request->query('u', 0);

        if ($signature === '' || $userId <= 0) {
            return response()->json(['success' => false, 'message' => 'Link unduhan tidak valid. Silakan klik Unduh lagi dari halaman produk.'], 403);
        }

        $now = (int) floor(time() / 300);
        $valid = hash_equals($this->downloadSignature($id, $userId, $now), $signature)
            || hash_equals($this->downloadSignature($id, $userId, $now - 1), $signature);
        if (!$valid) {
            return response()->json(['success' => false, 'message' => 'Link unduhan sudah kedaluwarsa. Silakan klik Unduh lagi.'], 403);
        }

        $material = \App\Models\EProductMaterial::findOrFail($id);
        $user = \App\Models\User::find($userId);
        $purchase = $user ? $this->paidPurchaseFor($user->id, $material) : null;
        if (!$purchase) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        return $this->sendMaterial($material, $user, $purchase);
    }

    /**
     * Unduh materi (cadangan / legacy, memakai header Authorization).
     */
    public function downloadMaterial(Request $request, $id)
    {
        $material = \App\Models\EProductMaterial::findOrFail($id);
        $purchase = $this->paidPurchaseFor($request->user()->id, $material);

        if (!$purchase) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Anda belum memiliki akses ke materi ini.'], 403);
        }

        return $this->sendMaterial($material, $request->user(), $purchase);
    }

    private function sendMaterial(\App\Models\EProductMaterial $material, $user, EProductPurchase $purchase)
    {
        $filePath = storage_path('app/public/' . $material->file_path);
        if (!$material->file_path || !file_exists($filePath)) {
            return response()->json(['success' => false, 'message' => 'File tidak ditemukan di server.'], 404);
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $fileName = $material->title . '.' . $ext;
        $noStore = ['Cache-Control' => 'private, no-store, max-age=0'];

        // HTML interaktif ditampilkan inline di tab baru, dalam sandbox.
        if (in_array($ext, ['html', 'htm'])) {
            $resp = response()->file($filePath, $noStore + [
                'Content-Type' => 'text/html',
                'Content-Disposition' => 'inline; filename="' . $fileName . '"',
                'Content-Security-Policy' => "frame-ancestors *; sandbox allow-scripts allow-same-origin",
            ]);
            $resp->headers->remove('X-Frame-Options');
            return $resp;
        }

        // PDF: cap identitas pembeli di setiap halaman.
        if ($ext === 'pdf') {
            $stamped = \App\Services\PdfWatermark::stamp($filePath, [
                'name'    => $user->name,
                'email'   => $user->email,
                'user_id' => $user->id,
                'ref'     => $purchase->reference ?: ('P' . $purchase->id),
            ]);
            if ($stamped) {
                return response()->download($stamped, $fileName, $noStore + ['Content-Type' => 'application/pdf'])
                    ->deleteFileAfterSend(true);
            }
            // Bila PDF tidak bisa diproses (mis. terenkripsi), kirim berkas asli.
        }

        return response()->streamDownload(function () use ($filePath) {
            $stream = fopen($filePath, 'rb');
            while (!feof($stream)) {
                echo fread($stream, 8192);
                flush();
            }
            fclose($stream);
        }, $fileName, $noStore + [
            'Content-Type' => mime_content_type($filePath) ?: 'application/octet-stream',
            'Content-Length' => filesize($filePath),
        ]);
    }
}