<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom voucher pada registrations ditambahkan ke migrasi 2026_11_09_000002
 * setelah migrasi itu sudah dijalankan di sebagian server, sehingga kolomnya
 * tidak pernah terbentuk di sana. Migrasi ini melengkapinya bila belum ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['e_product_purchases' => 'amount', 'course_enrollments' => 'amount', 'registrations' => 'total_amount'] as $table => $after) {
            if (!Schema::hasTable($table)) continue;

            $needCode = !Schema::hasColumn($table, 'voucher_code');
            $needDiscount = !Schema::hasColumn($table, 'discount_amount');
            if (!$needCode && !$needDiscount) continue;

            $hasAfter = Schema::hasColumn($table, $after);
            Schema::table($table, function (Blueprint $t) use ($needCode, $needDiscount, $after, $hasAfter) {
                if ($needCode) {
                    $col = $t->string('voucher_code')->nullable();
                    if ($hasAfter) $col->after($after);
                }
                if ($needDiscount) {
                    // voucher_code pasti ada di sini (sudah ada, atau ditambahkan di perintah yang sama).
                    $t->integer('discount_amount')->default(0)->after('voucher_code');
                }
            });
        }
    }

    public function down(): void
    {
        // Tidak menghapus apa pun: kolom ini milik migrasi voucher asli.
    }
};
