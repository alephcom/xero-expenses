<?php

namespace App\Enums;

/**
 * What AI assistants connected over MCP may do in an organisation, set by its admins.
 * Each level includes the ones before it. Members' own permissions still apply on top.
 */
enum McpAccess: string
{
    case Off = 'off';
    case Read = 'read';
    case Review = 'review';
    case Xero = 'xero';

    public function allows(self $required): bool
    {
        return $this->rank() >= $required->rank();
    }

    public function label(): string
    {
        return match ($this) {
            self::Off => __('Off'),
            self::Read => __('Read only'),
            self::Review => __('Read and mark as reviewed'),
            self::Xero => __('Full, including changes sent to Xero'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Off => __('AI assistants cannot see this organisation’s data.'),
            self::Read => __('Search expense lines and contacts, and see totals, sync status, missing receipts and the address to forward them to.'),
            self::Review => __('Also mark lines as reviewed or not reviewed, and correct what was read from receipts. Nothing is sent to Xero.'),
            self::Xero => __('Also set invoicing and customers, add notes to Xero history, attach receipts, and start a sync.'),
        };
    }

    private function rank(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
