<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Basis pengetahuan chatbot yang bisa diedit admin (FAQ, kebijakan, alur layanan).
     * Isi awal diambil dari informasi yang sebelumnya hard-coded di EventAssistantController.
     */
    public function up(): void
    {
        Schema::create('ai_knowledge_items', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('category', 60)->default('umum')->index();
            $table->text('content');
            $table->string('keywords')->nullable();            // kata kunci tambahan (pisahkan dengan koma)
            $table->boolean('is_pinned')->default(false);      // true = SELALU disertakan dalam prompt
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        $now = now();
        $rows = [
            [
                'title' => 'Metode Pembayaran', 'category' => 'pembayaran', 'is_pinned' => true,
                'keywords' => 'bayar,qris,transfer,gopay,ovo,dana,shopeepay,bank,m-banking',
                'content' => 'Amania mendukung pembayaran via QRIS (GoPay, OVO, Dana, ShopeePay, dan mobile banking seperti BCA, Mandiri, BRI, BNI) serta Transfer Bank Manual dengan upload bukti transfer.',
            ],
            [
                'title' => 'Verifikasi Pembayaran', 'category' => 'pembayaran', 'is_pinned' => true,
                'keywords' => 'verifikasi,konfirmasi,diverifikasi,lama,tripay,1x24',
                'content' => 'Pembayaran lewat gateway (Tripay) diverifikasi otomatis dan instan. Untuk transfer manual, admin memverifikasi maksimal 1x24 jam kerja.',
            ],
            [
                'title' => 'Kebijakan Refund', 'category' => 'kebijakan', 'is_pinned' => true,
                'keywords' => 'refund,pengembalian,dana,batal,pembatalan,uang kembali',
                'content' => 'Refund diperbolehkan untuk Webinar maksimal H-3 sebelum acara. Pengajuan kasus sengketa transaksi atau refund khusus diarahkan langsung ke Customer Service.',
            ],
            [
                'title' => 'Alur Pendaftaran Webinar', 'category' => 'webinar', 'is_pinned' => false,
                'keywords' => 'daftar,pendaftaran,tiket,tier,free,premium,qr,upload bukti',
                'content' => 'Pilih acara, pilih tier (Free/Premium), lakukan pembayaran, lalu upload bukti. Tiket dan QR Code terbit dengan status verified setelah pembayaran diverifikasi.',
            ],
            [
                'title' => 'Alur Pembelian E-Product', 'category' => 'e-product', 'is_pinned' => false,
                'keywords' => 'e-product,ebook,modul,template,unduh,download,beli,lifetime,seumur hidup',
                'content' => 'Checkout modul, bayar via QRIS/Tripay, dan file modul langsung terbuka di menu Unduhan Saya. E-Product berlisensi akses seumur hidup (sekali beli).',
            ],
            [
                'title' => 'Alur Kursus Online & Sertifikat', 'category' => 'kursus', 'is_pinned' => false,
                'keywords' => 'kursus,kelas,enroll,materi,video,ujian,kuis,sertifikat,lulus',
                'content' => 'Enroll kelas, selesaikan pembayaran, lalu seluruh video lesson dan modul langsung aktif. Kursus dilengkapi ujian evaluasi dan e-sertifikat resmi.',
            ],
        ];

        DB::table('ai_knowledge_items')->insert(array_map(
            fn ($r) => $r + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            $rows
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_knowledge_items');
    }
};
