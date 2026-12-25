<?php

namespace App\Services\Documents\Extraction;

use RuntimeException;
use Throwable;

/** The message is safe to show to a user. */
class ExtractionException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $retryable = false,
        public readonly ?ExtractionResult $result = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
