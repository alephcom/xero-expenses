<?php

namespace App\Mcp\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Makes changes that reach Xero a two-step process: the first call returns a preview and a token, and
 * the second applies it. A token works once, for the same user and tool, and only while the preview would
 * still read the same, so what is applied is always what was previewed.
 */
class WriteConfirmation
{
    public const TTL_MINUTES = 15;

    /**
     * @param  array<string, mixed>  $change
     */
    public function issue(User $user, string $tool, array $change): string
    {
        $token = Str::random(40);
        Cache::put($this->key($user, $token), $this->fingerprint($tool, $change), now()->addMinutes(self::TTL_MINUTES));

        return $token;
    }

    /**
     * @param  array<string, mixed>  $change
     */
    public function redeem(User $user, string $tool, array $change, string $token): bool
    {
        $key = $this->key($user, $token);

        // add() is atomic, so of several calls with the same token only one gets past here.
        if (! Cache::add($key.':used', true, now()->addMinutes(self::TTL_MINUTES))) {
            return false;
        }

        $expected = Cache::pull($key);

        return is_string($expected) && hash_equals($expected, $this->fingerprint($tool, $change));
    }

    private function key(User $user, string $token): string
    {
        return 'mcp-confirm:'.$user->id.':'.hash('sha256', $token);
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function fingerprint(string $tool, array $change): string
    {
        return hash('sha256', json_encode([$tool, $change], JSON_THROW_ON_ERROR));
    }
}
