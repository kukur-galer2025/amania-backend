<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Log percakapan chatbot (Amania Digital Assistant) untuk monitoring & evaluasi:
     * engine yang dipakai (gemini / fallback), alasan fallback, latensi, dan jumlah dokumen RAG.
     */
    public function up(): void
    {
        Schema::create('ai_chat_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index(); // null = guest
            $table->string('session_id', 100)->nullable()->index();
            $table->text('message');
            $table->longText('response')->nullable();
            $table->string('engine', 20)->index();          // gemini | fallback
            $table->string('model', 60)->nullable();
            $table->unsignedSmallInteger('http_code')->nullable();
            $table->string('finish_reason', 40)->nullable();
            $table->string('fallback_reason', 80)->nullable(); // no_api_key | http_400 | curl_error | empty_response ...
            $table->unsignedInteger('latency_ms')->nullable();      // total waktu respons
            $table->unsignedInteger('first_token_ms')->nullable();  // waktu sampai teks pertama muncul
            $table->unsignedSmallInteger('rag_docs')->default(0);   // jumlah dokumen relevan (top-k) yang disertakan
            $table->boolean('has_transaction')->default(false);     // apakah menyentuh data transaksi user
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_chat_logs');
    }
};
