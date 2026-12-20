<?php

namespace App\Services\Xero;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class XeroSsoService
{
    /**
     * @return array{verifier: string, challenge: string}
     */
    public static function newPkcePair(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return ['verifier' => $verifier, 'challenge' => $challenge];
    }

    public function authorizationUrl(string $state, ?string $nonce = null, ?string $codeChallenge = null): string
    {
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => config('services.xero.client_id'),
            'redirect_uri' => config('services.xero.redirect'),
            'scope' => implode(' ', config('services.xero.sso.scopes')),
            'state' => $state,
            ...($nonce !== null ? ['nonce' => $nonce] : []),
            ...($codeChallenge !== null ? ['code_challenge' => $codeChallenge, 'code_challenge_method' => 'S256'] : []),
        ]);

        return config('services.xero.authorize_url').'?'.$query;
    }

    /**
     * @return array<string, mixed>
     */
    public function exchangeCode(string $code, ?string $codeVerifier = null): array
    {
        $response = Http::asForm()->post(config('services.xero.token_url'), [
            'grant_type' => 'authorization_code',
            'client_id' => config('services.xero.client_id'),
            'client_secret' => config('services.xero.client_secret'),
            'redirect_uri' => config('services.xero.redirect'),
            'code' => $code,
            ...($codeVerifier !== null ? ['code_verifier' => $codeVerifier] : []),
        ]);

        $response->throw();

        return $response->json();
    }

    /**
     * @return array{sub: string, email: string, name: string}
     */
    public function verifyIdToken(string $idToken, string $expectedNonce = ''): array
    {
        $jwks = Cache::remember('xero_openid_jwks', 3600, function (): array {
            $response = Http::timeout(15)->get(config('services.xero.sso.jwks_uri'));
            $response->throw();

            return $response->json();
        });

        $keys = JWK::parseKeySet($jwks, 'RS256');
        JWT::$leeway = 60;
        $decoded = JWT::decode($idToken, $keys);

        $issuer = config('services.xero.sso.issuer');
        if (($decoded->iss ?? '') !== $issuer) {
            throw new RuntimeException('Invalid id_token issuer.');
        }

        $clientId = config('services.xero.client_id');
        $aud = $decoded->aud ?? null;
        if (is_array($aud)) {
            if (! in_array($clientId, $aud, true)) {
                throw new RuntimeException('Invalid id_token audience.');
            }
        } elseif ($aud !== $clientId) {
            throw new RuntimeException('Invalid id_token audience.');
        }

        // Binds the token to this browser session's sign-in attempt (replay protection).
        $nonce = $decoded->nonce ?? null;
        if ($expectedNonce === '' || ! is_string($nonce) || ! hash_equals($expectedNonce, $nonce)) {
            throw new RuntimeException('Invalid id_token nonce.');
        }

        $sub = $decoded->sub ?? null;
        if (! is_string($sub) || $sub === '') {
            throw new RuntimeException('Invalid id_token sub.');
        }

        $email = $decoded->email ?? null;
        if (! is_string($email) || $email === '') {
            throw new RuntimeException('Invalid id_token email.');
        }

        // Accounts are matched to existing users by email, so never trust an address the IdP flags as unverified.
        $verified = $decoded->email_verified ?? null;
        if ($verified === false || $verified === 'false') {
            throw new RuntimeException('id_token email is not verified.');
        }

        $name = $decoded->name ?? null;
        if (! is_string($name) || trim($name) === '') {
            $given = is_string($decoded->given_name ?? null) ? $decoded->given_name : '';
            $family = is_string($decoded->family_name ?? null) ? $decoded->family_name : '';
            $name = trim($given.' '.$family);
        }
        if ($name === '') {
            $name = explode('@', $email, 2)[0];
        }

        return [
            'sub' => $sub,
            'email' => $email,
            'name' => $name,
        ];
    }
}
