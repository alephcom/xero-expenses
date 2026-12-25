<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Stops tokens being issued to an OAuth client while a user disconnects it. Otherwise a renewal already past
 * its checks could store new tokens just after the disconnect revoked the old ones.
 */
class AssistantConnectionLock
{
    private const HOLD_SECONDS = 30;

    private const WAIT_SECONDS = 5;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws LockTimeoutException
     */
    public static function hold(string $clientId, Closure $callback): mixed
    {
        return Cache::lock(self::key($clientId), self::HOLD_SECONDS)->block(self::WAIT_SECONDS, $callback);
    }

    public static function key(string $clientId): string
    {
        // Some databases match ids regardless of case, so the lock has to as well.
        return 'assistant-connection:'.hash('sha256', strtolower($clientId));
    }
}
