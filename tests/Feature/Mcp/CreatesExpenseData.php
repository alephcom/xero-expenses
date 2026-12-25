<?php

namespace Tests\Feature\Mcp;

use App\Enums\McpAccess;
use App\Models\ExpenseLine;
use App\Models\LinkedTransactionLine;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroContact;
use Illuminate\Support\Str;

trait CreatesExpenseData
{
    private function organisation(string $name, McpAccess $access, ?User $member = null, string $role = 'reviewer', string $source = 'manual'): Organisation
    {
        $organisation = Organisation::create([
            'name' => $name,
            'slug' => Str::slug($name),
            'xero_tenant_id' => (string) Str::uuid(),
        ]);
        $organisation->mcp_access = $access;
        $organisation->save();

        if ($member !== null) {
            $organisation->users()->attach($member->id, ['role' => $role, 'source' => $source]);
        }

        return $organisation;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function line(Organisation $organisation, array $values = []): string
    {
        $line = [
            // Inserted as the sync does: Eloquent's date cast would add a time to the date.
            'organisation_id' => $organisation->id,
            'source_kind' => 'spend',
            'parent_transaction_id' => (string) Str::uuid(),
            'line_item_id' => (string) Str::uuid(),
            'occurred_on' => '2026-11-10',
            'line_amount' => 10,
            'currency_code' => 'USD',
            'account_code' => '400',
            'description' => 'Office supplies',
            ...$values,
        ];
        ExpenseLine::query()->insert($line);

        return "{$line['source_kind']}|{$line['parent_transaction_id']}|{$line['line_item_id']}";
    }

    private function contact(Organisation $organisation, string $name, bool $archived = false): string
    {
        return XeroContact::create([
            'organisation_id' => $organisation->id,
            'xero_contact_id' => (string) Str::uuid(),
            'name' => $name,
            'is_archived' => $archived,
        ])->xero_contact_id;
    }

    private function markInvoicedInXero(Organisation $organisation, string $lineId): void
    {
        [, $parent, $item] = explode('|', $lineId);
        LinkedTransactionLine::create([
            'organisation_id' => $organisation->id,
            'xero_linked_transaction_id' => (string) Str::uuid(),
            'source_transaction_id' => $parent,
            'source_line_item_id' => $item,
            'contact_id' => (string) Str::uuid(),
            'target_transaction_id' => (string) Str::uuid(),
        ]);
    }
}
