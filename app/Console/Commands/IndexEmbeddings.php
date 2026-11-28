<?php

namespace App\Console\Commands;

use App\Services\Ai\EmbeddingIndexer;
use Illuminate\Console\Command;

class IndexEmbeddings extends Command
{
    protected $signature = 'ai:index-embeddings {--force : Embed ulang semua potongan}';

    protected $description = 'Bangun/perbarui indeks vektor untuk retriever semantik chatbot (hanya potongan yang berubah)';

    public function handle(EmbeddingIndexer $indexer): int
    {
        $r = $indexer->sync((bool) $this->option('force'));

        $this->table(['Dokumen', 'Potongan', 'Di-embed', 'Tidak berubah', 'Dihapus', 'Menunggu'], [[$r['documents'], $r['chunks'], $r['embedded'], $r['unchanged'], $r['deleted'], $r['remaining']]]);
        if ($r['error']) {
            $this->error('Sebagian gagal: ' . $r['error']);

            return self::FAILURE;
        }
        if ($r['remaining'] > 0) {
            $this->info("{$r['remaining']} potongan dilanjutkan pada jadwal berikutnya (dibatasi agar tidak melampaui kuota per menit).");
        }

        return self::SUCCESS;
    }
}
