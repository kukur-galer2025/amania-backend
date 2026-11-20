<?php

namespace App\Services\Ai;

use App\Models\AiEmbedding;
use App\Models\AiKnowledgeItem;
use App\Models\Course;
use App\Models\EProduct;
use App\Models\Event;
use Illuminate\Support\Facades\Log;

/**
 * Membangun dan menjaga indeks vektor: katalog (webinar, e-product, kursus) dan basis pengetahuan admin
 * → dipotong (chunking) → di-embed → disimpan. Idempoten: hanya potongan baru/berubah yang di-embed ulang,
 * dan potongan milik dokumen yang sudah dihapus/tidak terbit dibuang.
 *
 * Data yang cepat berubah (kuota, status webinar) TIDAK diindeks; itu selalu dihitung live saat menjawab.
 */
class EmbeddingIndexer
{
    private const CHUNK_SIZE = 600;
    private const CHUNK_OVERLAP = 100;
    private const MAX_EVENTS = 200;

    public function __construct(
        private EmbeddingClient $client,
        private TextChunker $chunker,
        private PromptGuard $guard,
    ) {
    }

    /**
     * @return array{documents:int, chunks:int, embedded:int, unchanged:int, deleted:int, error:?string}
     */
    public function sync(bool $force = false): array
    {
        $stats = ['documents' => 0, 'chunks' => 0, 'embedded' => 0, 'unchanged' => 0, 'deleted' => 0, 'error' => null];

        $wanted = [];   // "type:id:chunk" => ['type','id','chunk','text','hash']
        foreach ($this->documents() as $doc) {
            $stats['documents']++;
            foreach ($this->chunker->split($doc['text'], self::CHUNK_SIZE, self::CHUNK_OVERLAP) as $i => $piece) {
                // Setiap potongan diawali judul agar konteksnya tidak hilang ketika berdiri sendiri.
                $text = $i === 0 ? $piece : "{$doc['title']}\n{$piece}";
                $key = "{$doc['type']}:{$doc['id']}:{$i}";
                $wanted[$key] = [
                    'type' => $doc['type'], 'id' => $doc['id'], 'chunk' => $i, 'text' => $text,
                    'hash' => sha1($this->client->model() . '|' . $this->client->dimensions() . '|' . $text),
                ];
            }
        }
        $stats['chunks'] = count($wanted);

        $existing = AiEmbedding::query()->get(['id', 'source_type', 'source_id', 'chunk_index', 'content_hash', 'model', 'dims'])
            ->keyBy(fn ($e) => "{$e->source_type}:{$e->source_id}:{$e->chunk_index}");

        $todo = [];
        foreach ($wanted as $key => $w) {
            $row = $existing[$key] ?? null;
            if (!$force && $row && $row->content_hash === $w['hash'] && $row->model === $this->client->model() && (int) $row->dims === $this->client->dimensions()) {
                $stats['unchanged']++;
                continue;
            }
            $todo[$key] = $w;
        }

        // Buang potongan yatim (dokumen dihapus/tidak terbit/teks memendek).
        $orphans = $existing->keys()->diff(array_keys($wanted));
        if ($orphans->isNotEmpty()) {
            $stats['deleted'] = AiEmbedding::whereIn('id', $existing->filter(fn ($e, $key) => $orphans->contains($key))->pluck('id'))->delete();
        }

        if ($todo) {
            try {
                $vectors = $this->client->embedDocuments(array_column($todo, 'text'));
                $i = 0;
                foreach ($todo as $w) {
                    AiEmbedding::updateOrCreate(
                        ['source_type' => $w['type'], 'source_id' => $w['id'], 'chunk_index' => $w['chunk']],
                        ['content' => $w['text'], 'content_hash' => $w['hash'], 'model' => $this->client->model(),
                         'dims' => $this->client->dimensions(), 'vector' => VectorMath::pack($vectors[$i++])]
                    );
                    $stats['embedded']++;
                }
            } catch (\Throwable $e) {
                // Indeks lama tetap dipakai; retrieval hibrida turun ke kata kunci bila indeks kosong.
                $stats['error'] = $e->getMessage();
                Log::warning('Indexing embedding gagal: ' . $e->getMessage());
            }
        }

        SemanticRetriever::flushCache();

        return $stats;
    }

    /** @return array<int, array{type:string,id:int,title:string,text:string}> */
    private function documents(): array
    {
        $s = fn (?string $v, int $max = 2000) => $this->guard->sanitize(strip_tags((string) $v), $max);
        $docs = [];

        foreach (Event::orderByDesc('start_time')->limit(self::MAX_EVENTS)->get() as $e) {
            $docs[] = ['type' => 'event', 'id' => $e->id, 'title' => $s($e->title, 200),
                'text' => $s($e->title, 200) . "\nWebinar/seminar. Lokasi: " . $s($e->venue ?: 'Online', 100) . "\n" . $s($e->description)];
        }
        foreach (EProduct::where('is_published', true)->with('category')->get() as $p) {
            $docs[] = ['type' => 'eproduct', 'id' => $p->id, 'title' => $s($p->title, 200),
                'text' => $s($p->title, 200) . "\nE-product, kategori: " . $s($p->category?->name ?? 'Modul Digital', 60) . "\n" . $s($p->description)];
        }
        foreach (Course::where('is_published', true)->with('category')->get() as $c) {
            $docs[] = ['type' => 'course', 'id' => $c->id, 'title' => $s($c->title, 200),
                'text' => $s($c->title, 200) . "\nKursus online, level: " . $s($c->level ?? 'semua', 30) . ', kategori: ' . $s($c->category?->name ?? 'Pelatihan', 60) . "\n" . $s($c->description)];
        }
        try {
            foreach (AiKnowledgeItem::where('is_active', true)->get() as $k) {
                $docs[] = ['type' => 'knowledge', 'id' => $k->id, 'title' => (string) $k->title,
                    'text' => $k->title . "\nKategori: " . $k->category . ($k->keywords ? "\nKata kunci: {$k->keywords}" : '') . "\n" . $k->content];
            }
        } catch (\Throwable $e) {
            // tabel pengetahuan belum ada: lewati
        }

        return $docs;
    }
}
