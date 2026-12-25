<?php

namespace App\Services\Documents;

use App\Models\Document;

final class DocumentStoreResult
{
    public function __construct(
        public readonly Document $document,
        public readonly bool $duplicate,
    ) {}
}
