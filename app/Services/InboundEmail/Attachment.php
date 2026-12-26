<?php

namespace App\Services\InboundEmail;

final class Attachment
{
    public function __construct(
        public readonly string $name,
        public readonly string $mime,
        public readonly string $contents,
        public readonly bool $inline,
    ) {}
}
