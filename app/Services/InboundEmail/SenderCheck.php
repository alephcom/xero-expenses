<?php

namespace App\Services\InboundEmail;

use App\Models\AllowedSender;
use App\Models\Organisation;

class SenderCheck
{
    /** The identifier Cloudflare puts on the results it adds itself. */
    public const AUTH_SERVER = 'mx.cloudflare.net';

    /**
     * Accept when the From address is a member or allowed and DMARC passes, or the envelope sender
     * is allowed and SPF passes for its domain.
     */
    public function accepts(Organisation $organisation, ?string $from, ?string $envelopeFrom, ?string $results): bool
    {
        if ($results === null) {
            return false;
        }

        $results = trim((string) preg_replace('/\([^()]*\)/', ' ', mb_strtolower($results)));
        $segments = array_map('trim', explode(';', $results));

        if (strtok((string) array_shift($segments), " \t\r\n") !== self::AUTH_SERVER) {
            return false;
        }

        $allowed = AllowedSender::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->pluck('value')
            ->all();

        if ($from !== null
            && $this->passes($segments, 'dmarc', 'header.from', $this->domain($from))
            && ($this->listed($from, $allowed) || $this->isMember($organisation, $from))) {
            return true;
        }

        $envelopeFrom = mb_strtolower((string) $envelopeFrom);

        return $envelopeFrom !== ''
            && $this->listed($envelopeFrom, $allowed)
            && $this->passes($segments, 'spf', 'smtp.mailfrom', $this->domain($envelopeFrom));
    }

    /** @param list<string> $segments */
    private function passes(array $segments, string $method, string $property, string $domain): bool
    {
        foreach ($segments as $segment) {
            if (! preg_match('/^'.$method.'\s*=\s*pass\b/', $segment)) {
                continue;
            }

            if (! preg_match('/\b'.preg_quote($property, '/').'\s*=\s*"?([^\s"]+)/', $segment, $match)) {
                continue;
            }

            // The property may be a whole address or just the domain.
            $checked = $this->domain('@'.ltrim($match[1], '@'));

            // DMARC reports the organisational domain for mail from a subdomain.
            if ($checked === $domain || ($method === 'dmarc' && str_contains($checked, '.') && str_ends_with($domain, '.'.$checked))) {
                return true;
            }
        }

        return false;
    }

    private function domain(string $address): string
    {
        return substr((string) strrchr($address, '@'), 1);
    }

    /** @param list<string> $allowed */
    private function listed(string $address, array $allowed): bool
    {
        return in_array($address, $allowed, true) || in_array($this->domain($address), $allowed, true);
    }

    private function isMember(Organisation $organisation, string $address): bool
    {
        return $organisation->users()->whereRaw('lower(users.email) = ?', [$address])->exists();
    }
}
