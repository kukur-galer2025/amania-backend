<?php

namespace App\Services\Ai;

use App\Models\AiEmbedding;
use Illuminate\Support\Facades\Cache;

/**
 * Pencarian semantik: kueri → embedding → kemiripan kosinus terhadap seluruh potongan terindeks →
 * dikelompokkan per dokumen (skor = potongan terbaik). Aman gagal: indeks kosong / API bermasalah → [].
 */
class SemanticRetriever
{
    /** Skor minimum mutlak, dan selisih maksimum dari hasil teratas (relatif) agar hasil lemah tidak ikut. */
    public const MIN_SCORE = 0.65;
    public const MARGIN = 0.08;
    private const CACHE_KEY = 'ai_assistant:vectors:v1';

    public function __construct(private EmbeddingClient $client)
    {
    }

    public static function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * @return array<int, array{type:string, id:int, score:float}> terurut dari paling mirip
     */
    public function search(string $query, int $limit = 8, bool $filter = true): array
    {
        $index = $this->index();
        if (!$index) {
            return [];
        }
        $q = $this->client->embedQuery($query);
        if (!$q) {
            return [];
        }

        $best = [];
        foreach ($index as $row) {
            $score = VectorMath::dot($q, VectorMath::unpack($row['vector']));
            $key = $row['type'] . ':' . $row['id'];
            if (!isset($best[$key]) || $score > $best[$key]['score']) {
                $best[$key] = ['type' => $row['type'], 'id' => $row['id'], 'score' => round($score, 4)];
            }
        }
        usort($best, fn ($a, $b) => $b['score'] <=> $a['score']);

        if ($filter && $best) {
            $top = $best[0]['score'];
            $best = array_values(array_filter($best, fn ($b) => $b['score'] >= self::MIN_SCORE && $b['score'] >= $top - self::MARGIN));
        }

        return array_slice($best, 0, $limit);
    }

    /** Ringkasan indeks untuk panel admin. */
    public function status(): array
    {
        $rows = AiEmbedding::query();
        $count = (clone $rows)->count();

        return [
            'chunks'       => $count,
            'documents'    => (int) (clone $rows)->selectRaw("COUNT(DISTINCT CONCAT(source_type, ':', source_id)) as n")->value('n'),
            'model'        => $this->client->model(),
            'dims'         => $this->client->dimensions(),
            'last_indexed' => $count ? (clone $rows)->max('updated_at') : null,
            'available'    => $this->client->isAvailable(),
        ];
    }

    /** @return array<int, array{type:string,id:int,vector:string}> */
    private function index(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, 300, fn () => AiEmbedding::query()
                ->where('model', $this->client->model())->where('dims', $this->client->dimensions())
                ->get(['source_type', 'source_id', 'vector'])
                ->map(fn ($r) => ['type' => $r->source_type, 'id' => (int) $r->source_id, 'vector' => (string) $r->vector])
                ->all());
        } catch (\Throwable $e) {
            return []; // tabel belum dimigrasi: retrieval kata kunci tetap berjalan
        }
    }
}
