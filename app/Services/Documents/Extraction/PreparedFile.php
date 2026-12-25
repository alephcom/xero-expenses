<?php

namespace App\Services\Documents\Extraction;

/** A file in a form the API accepts. */
final class PreparedFile
{
    public function __construct(
        public readonly string $contents,
        public readonly string $mime,
        /** Set when the original could not be shown in a browser, so a converted copy should be kept. */
        public readonly bool $converted = false,
    ) {}
}
