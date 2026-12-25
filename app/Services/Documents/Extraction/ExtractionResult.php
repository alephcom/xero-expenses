<?php

namespace App\Services\Documents\Extraction;

final class ExtractionResult
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        public readonly string $model,
        public readonly ?string $stopReason,
        public readonly ?array $data,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
    ) {}

    /** Estimated US dollars at list price, or null for a model without a known price. */
    public function costUsd(): ?float
    {
        $price = config('services.anthropic.prices')[$this->model] ?? null;

        return $price === null ? null : ($this->inputTokens * $price[0] + $this->outputTokens * $price[1]) / 1_000_000;
    }
}
