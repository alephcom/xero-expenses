<?php

namespace App\Services\Documents\Matching;

use Illuminate\Support\Collection;

final class MatchResult
{
    /**
     * @param  Collection<int, MatchCandidate>  $likely  Best first
     * @param  Collection<int, MatchCandidate>  $others  Too weak to propose, offered for a person to choose
     */
    public function __construct(
        public readonly Collection $likely,
        public readonly Collection $others,
        public readonly ?MatchCandidate $suggested = null,
    ) {}
}
