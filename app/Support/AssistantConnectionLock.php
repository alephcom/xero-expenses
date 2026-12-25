<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * Stops tokens being issued to an OAuth client while a user disconnects it. Otherwise a renewal already past
 * its checks could store new tokens just after the disconnect revoked the old ones.
 *
 * Locks the client's row rather than using a cache lock, which could expire before the tokens are stored.
 */
class AssistantConnectionLock
{
    /**
     * @template T
     *
     * @param  list<string>  $clientIds
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function hold(array $clientIds, Closure $callback): mixed
    {
        return DB::transaction(function () use ($clientIds, $callback): mixed {
            Passport::client()->newQuery()->whereKey($clientIds)->orderBy('id')->lockForUpdate()->pluck('id');

            return $callback();
        });
    }
}
