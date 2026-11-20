<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bahan evaluasi routing tiga tingkat: tingkat yang dipilih, intent, tingkat keyakinan router,
     * dan token ASLI yang dipakai LLM (usageMetadata dari Gemini).
     */
    public function up(): void
    {
        Schema::table('ai_chat_logs', function (Blueprint $table) {
            $table->string('route', 1)->nullable()->after('engine')->index();   // A (tanpa LLM) | B (LLM konteks kecil) | C (LLM konteks penuh)
            $table->string('intent', 40)->nullable()->after('route');
            $table->decimal('confidence', 4, 3)->nullable()->after('intent');   // 0.000 – 0.990
            $table->unsignedInteger('tokens_in')->nullable()->after('confidence');
            $table->unsignedInteger('tokens_out')->nullable()->after('tokens_in');
        });
    }

    public function down(): void
    {
        Schema::table('ai_chat_logs', function (Blueprint $table) {
            $table->dropColumn(['route', 'intent', 'confidence', 'tokens_in', 'tokens_out']);
        });
    }
};
