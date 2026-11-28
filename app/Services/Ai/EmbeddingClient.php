<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Klien embedding Gemini (gemini-embedding-001, 768 dimensi).
 *
 * - Dokumen: batchEmbedContents (taskType RETRIEVAL_DOCUMENT), dipakai saat indexing.
 * - Kueri: embedContent (taskType RETRIEVAL_QUERY), di-cache 24 jam per teks.
 * - Pemutus sirkuit: bila API gagal, kueri berikutnya dilewati 60 detik (retrieval turun ke kata kunci)
 *   sehingga gangguan embedding tidak menambah latensi setiap pesan.
 */
class EmbeddingClient
{
    public const DEFAULT_MODEL = 'gemini-embedding-001';
    public const DIMS = 768;
    private const BATCH = 50;
    private const BREAKER_KEY = 'ai_assistant:embedding:down';

    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public function model(): string
    {
        return (string) (config('services.gemini.embedding_model') ?: self::DEFAULT_MODEL);
    }

    public function dimensions(): int
    {
        return self::DIMS;
    }

    /** Jumlah teks per permintaan batch; pengindeks menyimpan hasil per batch agar kemajuan tidak hilang. */
    public function batchSize(): int
    {
        return self::BATCH;
    }

    public function isAvailable(): bool
    {
        return (bool) config('services.gemini.api_key');
    }

    /**
     * Embed banyak dokumen sekaligus. Melempar pengecualian bila gagal (pemanggil memutuskan cara menanganinya).
     *
     * @param  string[]  $texts
     * @return float[][] vektor ternormalisasi, urutan sama dengan $texts
     */
    public function embedDocuments(array $texts): array
    {
        $out = [];
        foreach (array_chunk(array_values($texts), self::BATCH) as $batch) {
            $out = array_merge($out, $this->batch($batch, 'RETRIEVAL_DOCUMENT'));
        }

        return $out;
    }

    /** Embed kueri pengguna. null bila tidak tersedia/gagal (jangan sampai mengganggu chat). */
    public function embedQuery(string $query): ?array
    {
        $query = trim($query);
        if ($query === '' || !$this->isAvailable()) {
            return null;
        }

        $cacheKey = 'ai_assistant:qvec:' . sha1($this->model() . '|' . mb_strtolower($query));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        if (Cache::has(self::BREAKER_KEY)) {
            return null;
        }

        try {
            $vec = $this->batch([mb_substr($query, 0, 2000)], 'RETRIEVAL_QUERY', timeout: 6, retries: 0)[0] ?? null;
        } catch (\Throwable $e) {
            Cache::put(self::BREAKER_KEY, 1, 60);
            Log::warning('Embedding kueri gagal; retrieval memakai kata kunci selama 60 detik: ' . $e->getMessage());

            return null;
        }
        if ($vec) {
            Cache::put($cacheKey, $vec, now()->addDay());
        }

        return $vec;
    }

    /** @return float[][] */
    private function batch(array $texts, string $taskType, int $timeout = 30, int $retries = 2): array
    {
        $key = config('services.gemini.api_key');
        if (!$key) {
            throw new \RuntimeException('GEMINI_API_KEY belum diatur.');
        }
        $model = $this->model();
        $payload = ['requests' => array_map(fn ($t) => [
            'model'                => "models/{$model}",
            'content'              => ['parts' => [['text' => $t]]],
            'taskType'             => $taskType,
            'outputDimensionality' => self::DIMS,
        ], $texts)];

        $attempt = 0;
        while (true) {
            $res = Http::connectTimeout(4)->timeout($timeout)->withHeaders(['x-goog-api-key' => $key])
                ->post(self::ENDPOINT . "{$model}:batchEmbedContents", $payload);

            if ($res->successful()) {
                $emb = $res->json('embeddings') ?? [];
                if (count($emb) !== count($texts)) {
                    throw new \RuntimeException('Jumlah vektor dari API tidak sesuai jumlah teks.');
                }

                return array_map(fn ($e) => VectorMath::normalize(array_map('floatval', $e['values'] ?? [])), $emb);
            }
            // 429 tidak dicoba ulang: batas per menit belum pulih dalam beberapa detik, dan setiap teks
            // dalam batch dihitung sebagai satu permintaan sehingga coba ulang justru menghabiskan kuota harian.
            if ($res->status() === 429) {
                throw new EmbeddingRateLimited('Embedding API HTTP 429: ' . mb_substr($res->body(), 0, 200));
            }
            if ($attempt >= $retries || !in_array($res->status(), [500, 503], true)) {
                throw new \RuntimeException("Embedding API HTTP {$res->status()}: " . mb_substr($res->body(), 0, 200));
            }
            $attempt++;
            sleep(2 * $attempt);
        }
    }
}
