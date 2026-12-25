<?php

namespace App\Services\Documents\Matching;

use App\Models\XeroTransaction;

final class MatchCandidate
{
    /** @param  list<string>  $reasons */
    public function __construct(
        public readonly XeroTransaction $transaction,
        public readonly int $score,
        public readonly array $reasons,
        public readonly ?string $contactName,
    ) {}
}
