<?php

namespace App\Queries\ExpenseReview;

use App\Models\XeroAccount;
use Illuminate\Support\Facades\DB;

/**
 * The account a supplier's other purchases are usually coded to, counting accounts chosen here over
 * the ones still in Xero.
 */
class AccountSuggestionQuery
{
    /**
     * @return ?array{account_id: string, code: ?string, name: ?string, uses: int, total: int}
     */
    public function forSupplier(int $organisationId, ?string $contactId, string $exceptTransactionId): ?array
    {
        if ($contactId === null || $contactId === '') {
            return null;
        }

        $rows = DB::table('expense_lines as el')
            ->leftJoin('line_reviews as lr', function ($join): void {
                $join->on('lr.organisation_id', '=', 'el.organisation_id')
                    ->on('lr.source_kind', '=', 'el.source_kind')
                    ->on('lr.parent_transaction_id', '=', 'el.parent_transaction_id')
                    ->on('lr.line_item_id', '=', 'el.line_item_id');
            })
            ->join('xero_accounts as xa', function ($join): void {
                $join->on('xa.organisation_id', '=', 'el.organisation_id')
                    ->whereRaw('LOWER(xa.xero_account_id) = LOWER(COALESCE(lr.chosen_account_id, el.account_id))');
            })
            ->where('el.organisation_id', $organisationId)
            ->where('el.parent_contact_id', $contactId)
            ->where('el.parent_transaction_id', '!=', $exceptTransactionId)
            ->whereIn('xa.type', XeroAccount::EXPENSE_TYPES)
            ->groupBy('xa.xero_account_id', 'xa.code', 'xa.name', 'xa.is_archived')
            ->selectRaw('xa.xero_account_id, xa.code, xa.name, xa.is_archived, COUNT(*) as uses, MAX(el.occurred_on) as last_used')
            ->orderByDesc('uses')
            ->orderByDesc('last_used')
            ->orderBy('xa.xero_account_id')
            ->get();

        $top = $rows->first(fn (object $row): bool => ! $row->is_archived);

        return $top === null ? null : [
            'account_id' => (string) $top->xero_account_id,
            'code' => $top->code,
            'name' => $top->name,
            'uses' => (int) $top->uses,
            'total' => (int) $rows->sum('uses'),
        ];
    }
}
