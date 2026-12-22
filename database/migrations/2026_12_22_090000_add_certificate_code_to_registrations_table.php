<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sertifikat event otomatis: setiap pendaftaran yang berhak mendapat nomor
 * sertifikat unik (dibuat saat sertifikat pertama kali diunduh) yang bisa
 * diverifikasi publik lewat QR di sertifikat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->string('certificate_code', 40)->nullable()->unique()->after('discount_amount');
            $table->timestamp('certificate_issued_at')->nullable()->after('certificate_code');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropUnique(['certificate_code']);
            $table->dropColumn(['certificate_code', 'certificate_issued_at']);
        });
    }
};
