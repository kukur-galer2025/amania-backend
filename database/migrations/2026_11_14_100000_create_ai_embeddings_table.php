<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Indeks vektor untuk pencarian semantik (retriever embedding) pada arsitektur RAG hibrida.
     * Katalog Amania kecil (puluhan dokumen), jadi vektor disimpan di MySQL dan kemiripan kosinus dihitung di aplikasi;
     * tidak butuh basis data vektor terpisah (FAISS/Qdrant) yang akan menambah infrastruktur.
     */
    public function up(): void
    {
        Schema::create('ai_embeddings', function (Blueprint $table) {
            $table->id();
            $table->string('source_type', 20);                 // event | eproduct | course | knowledge
            $table->unsignedBigInteger('source_id');
            $table->unsignedSmallInteger('chunk_index')->default(0);
            $table->text('content');                           // potongan teks yang di-embed (untuk audit)
            $table->char('content_hash', 40);                  // sha1(model|dimensi|teks): embed ulang hanya bila berubah
            $table->string('model', 60);
            $table->unsignedSmallInteger('dims');
            $table->longText('vector');                        // base64(pack('g*')) float32 ternormalisasi
            $table->timestamps();

            $table->unique(['source_type', 'source_id', 'chunk_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_embeddings');
    }
};
