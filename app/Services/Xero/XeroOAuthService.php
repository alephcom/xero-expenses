<?php

namespace App\Services\Xero;

use App\Exceptions\XeroReauthorizationRequiredException;
use App\Models\Organisation;
use App\Models\XeroConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

class XeroOAuthService
{
    public function authorizationUrl(string $state): string
    {
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => config('services.xero.client_id'),
            'redirect_uri' => config('services.xero.redirect'),
            'scope' => implode(' ', config('services.xero.scopes')),
            'state' => $state,
        ]);

        return config('services.xero.authorize_url').'?'.$query;
    }

    /**
     * @return array{access_token: string, refresh_token: string, expires_in: int, token_type?: string, scope?: string}
     */
    public function exchangeCode(string $code): array
    {
        $response = Http::asForm()->post(config('services.xero.token_url'), [
            'grant_type' => 'authorization_code',
            'client_id' => config('services.xero.client_id'),
            'client_secret' => config('services.xero.client_secret'),
            'redirect_uri' => config('services.xero.redirect'),
            'code' => $code,
        ]);

        $response->throw();

        return $response->json();
    }

    /**
     * @return array{access_token: string, refresh_token: string, expires_in: int, token_type?: string, scope?: string}
     */
    public function refreshToken(string $refreshToken): array
    {
        $response = Http::asForm()->post(config('services.xero.token_url'), [
            'grant_type' => 'refresh_token',
            'client_id' => config('services.xero.client_id'),
            'client_secret' => config('services.xero.client_secret'),
            'refresh_token' => $refreshToken,
        ]);

        $response->throw();

        return $response->json();
    }

    /**
     * @return list<array{tenantId: string, tenantType: string, tenantName: string}>
     */
    public function fetchConnections(string $accessToken): array
    {
        $response = Http::withToken($accessToken)
            ->acceptJson()
            ->get(config('services.xero.connections_url'));

        $response->throw();

        return $response->json();
    }

    /**
     * Refresh tokens for a connection (and its batch peers) under a lock.
     *
     * Xero refresh tokens are single-use and shared by every organisation in an OAuth batch,
     * so concurrent refreshes would spend the same token twice. Inside the lock the stored
     * token is re-read: if another process already replaced $staleAccessToken with a token
     * that is still valid, that token is kept instead of refreshing again.
     */
    public function refreshConnectionTokens(XeroConnection $connection, string $staleAccessToken): void
    {
        $batchId = Organisation::query()->whereKey($connection->organisation_id)->value('oauth_batch_id');
        $lockKey = 'xero_token_refresh:'.($batchId ?: 'organisation:'.$connection->organisation_id);

        Cache::lock($lockKey, 60)->block(30, function () use ($connection, $staleAccessToken): void {
            $current = XeroConnection::withoutGlobalScopes()->findOrFail($connection->id);

            if ($current->access_token !== $staleAccessToken
                && $current->expires_at->greaterThan(now()->addMinute())) {
                return;
            }

            try {
                $payload = $this->refreshToken($current->refresh_token);
            } catch (RequestException $e) {
                if ($e->response->json('error') === 'invalid_grant') {
                    $this->markReauthorizationRequired($current);

                    throw new XeroReauthorizationRequiredException($e);
                }

                throw $e;
            }

            $this->applyRefreshResponse($current, $payload);
        });
    }

    /**
     * The refresh token is shared by every organisation in the OAuth batch, so flag them all.
     */
    private function markReauthorizationRequired(XeroConnection $connection): void
    {
        $batchId = Organisation::query()->whereKey($connection->organisation_id)->value('oauth_batch_id');

        $organisationIds = $batchId
            ? Organisation::query()->where('oauth_batch_id', $batchId)->pluck('id')
            : collect([$connection->organisation_id]);

        // refresh_token is encrypted with a random IV, so match on the decrypted value in PHP. Each row is
        // re-read under a row lock so a reconnect that replaced the token between the failed refresh and
        // this write is not flagged again with a stale decision.
        DB::transaction(function () use ($organisationIds, $connection): void {
            $ids = XeroConnection::withoutGlobalScopes()->whereIn('organisation_id', $organisationIds)->pluck('id');

            foreach ($ids as $id) {
                $candidate = XeroConnection::withoutGlobalScopes()->lockForUpdate()->find($id);

                if ($candidate !== null && $candidate->refresh_token === $connection->refresh_token) {
                    $candidate->forceFill(['reauthorization_required_at' => now()])->save();
                }
            }
        });

        $connection->forceFill(['reauthorization_required_at' => now()]);
    }

    public function applyRefreshResponse(XeroConnection $connection, array $payload): void
    {
        $connection->access_token = $payload['access_token'];
        if (! empty($payload['refresh_token'])) {
            $connection->refresh_token = $payload['refresh_token'];
        }
        $connection->expires_at = now()->addSeconds((int) ($payload['expires_in'] ?? 1800));
        $connection->token_type = $payload['token_type'] ?? $connection->token_type;
        $connection->scopes = $payload['scope'] ?? $connection->scopes;
        $connection->reauthorization_required_at = null;
        $connection->save();

        $batchId = $connection->organisation->oauth_batch_id;
        if (! $batchId) {
            return;
        }

        $expiresAt = $connection->expires_at;
        $access = $payload['access_token'];
        $refresh = $payload['refresh_token'] ?? $connection->refresh_token;

        $peerOrganisationIds = Organisation::query()
            ->where('oauth_batch_id', $batchId)
            ->where('id', '!=', $connection->organisation_id)
            ->pluck('id');

        foreach (
            XeroConnection::withoutGlobalScopes()
                ->whereIn('organisation_id', $peerOrganisationIds)
                ->cursor() as $peer
        ) {
            $peer->access_token = $access;
            $peer->refresh_token = $refresh;
            $peer->expires_at = $expiresAt;
            $peer->token_type = $connection->token_type;
            $peer->scopes = $connection->scopes;
            $peer->reauthorization_required_at = null;
            $peer->save();
        }
    }
}
