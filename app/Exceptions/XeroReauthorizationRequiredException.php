<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Xero rejected the stored refresh token (invalid_grant). Retrying cannot help:
 * an admin must reconnect Xero to issue new tokens.
 */
class XeroReauthorizationRequiredException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            'The Xero connection has expired or was revoked. Please reconnect Xero from the dashboard.',
            0,
            $previous,
        );
    }
}
