<?php

namespace App\Services\Ai;

/**
 * Hasil keputusan router untuk satu pesan.
 *
 *  A = dijawab TANPA LLM (data langsung dari database + templat)
 *  B = LLM dengan konteks KECIL (hanya domain yang relevan)
 *  C = LLM dengan konteks PENUH (perilaku awal; jalur paling aman)
 *
 * Prinsip: keraguan selalu naik (A → B → C), tidak pernah turun.
 */
final class RouteDecision
{
    public const TIER_A = 'A';
    public const TIER_B = 'B';
    public const TIER_C = 'C';

    /**
     * @param string[]             $signals  petunjuk yang memengaruhi skor (untuk audit/evaluasi)
     * @param array<string, mixed> $entities mis. ['code' => 'TK-123'], ['faq' => [...]]
     */
    public function __construct(
        public string $tier,
        public string $intent,
        public ?string $domain,
        public float $confidence,
        public array $signals = [],
        public array $entities = [],
        public string $reason = '',
    ) {
    }

    /** Jalur paling aman: LLM konteks penuh. */
    public static function full(string $reason, array $signals = [], float $confidence = 0.0): self
    {
        return new self(self::TIER_C, 'general', null, $confidence, $signals, [], $reason);
    }

    /** Turunkan ke tingkat lebih mahal (tidak pernah ke tingkat lebih murah). */
    public function escalated(string $reason): self
    {
        $next = $this->tier === self::TIER_A && $this->domain !== null ? self::TIER_B : self::TIER_C;

        return new self($next, $this->intent, $this->domain, $this->confidence, $this->signals, $this->entities, $reason);
    }

    public function isRule(): bool
    {
        return $this->tier === self::TIER_A;
    }
}
