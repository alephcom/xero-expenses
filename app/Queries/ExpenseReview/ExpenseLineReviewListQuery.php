<?php

namespace App\Queries\ExpenseReview;

use App\Models\ReceiptExemption;
use App\Models\XeroContact;
use App\Support\ExpenseLineKey;
use App\Support\TextSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ExpenseLineReviewListQuery
{
    /** @var list<string> */
    public const SORTABLE = [
        'occurred_on',
        'source_kind',
        'parent_reference',
        'account_code',
        'account_name',
        'description',
        'line_amount',
        'parent_contact_name',
        'linked_contact_name',
        'selected_contact_name',
        'notes',
        'is_reviewed',
    ];

    /**
     * Active contacts only; archived contacts stay in the table so existing links keep their names.
     *
     * @return list<array{id: string, name: string}>
     */
    public function contactsForPicker(int $organisationId): array
    {
        return XeroContact::withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->where('is_archived', false)
            ->orderBy('name')
            ->get(['xero_contact_id', 'name'])
            ->map(fn (XeroContact $c) => [
                'id' => (string) $c->xero_contact_id,
                'name' => $c->name,
            ])
            ->values()
            ->all();
    }

    public function paginate(ExpenseLineReviewListCriteria $criteria, int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        return $this->selectRows($this->baseQuery($criteria))
            ->orderBy($this->sortSqlColumn($criteria->sortColumn), $this->sortDirectionSql($criteria->sortDirection))
            ->orderBy('el.parent_transaction_id')
            ->orderBy('el.line_item_id')
            ->paginate($perPage, page: $page);
    }

    /**
     * One row per purchase (spend money transaction or bill) that has at least one matching line.
     */
    public function paginatePurchases(ExpenseLineReviewListCriteria $criteria, int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        $direction = $this->sortDirectionSql($criteria->sortDirection);
        $aggregate = $direction === 'asc' ? 'MIN' : 'MAX';
        $sort = $criteria->sortColumn === 'line_amount'
            ? 'COALESCE(MAX(xt.total), SUM(el.line_amount))'
            : $aggregate.'('.$this->sortSqlColumn($criteria->sortColumn).')';

        return $this->baseQuery($criteria)
            ->groupBy('el.source_kind', 'el.parent_transaction_id')
            ->selectRaw('el.source_kind, el.parent_transaction_id, MIN(el.occurred_on) as occurred_on,
                COALESCE(MAX(xt.total), SUM(el.line_amount)) as total, COUNT(*) as line_count,
                MAX(el.currency_code) as currency_code, MAX(el.parent_reference) as parent_reference,
                MAX(xc_parent.name) as contact_name,
                MAX(CASE WHEN xt.has_attachments THEN 1 ELSE 0 END) as has_file,
                MAX(CASE WHEN rx_purchase.id IS NULL AND rx_supplier.id IS NULL THEN 0 ELSE 1 END) as receipt_not_needed')
            ->orderByRaw($sort.' '.$direction)
            ->orderBy('el.parent_transaction_id')
            ->orderBy('el.source_kind')
            ->paginate($perPage, page: $page);
    }

    /**
     * The matching lines of the given purchases, in the order the list is sorted.
     *
     * @param  list<string>  $transactionIds
     * @return Collection<int, object>
     */
    public function linesOfPurchases(ExpenseLineReviewListCriteria $criteria, array $transactionIds): Collection
    {
        return $this->selectRows($this->baseQuery($criteria))
            ->whereIn('el.parent_transaction_id', $transactionIds)
            ->orderBy($this->sortSqlColumn($criteria->sortColumn), $this->sortDirectionSql($criteria->sortDirection))
            // Synced lines are inserted in the order Xero lists them.
            ->orderBy('el.id')
            ->get();
    }

    /**
     * Every line of one purchase, whatever the filters.
     *
     * @return Collection<int, object>
     */
    public function linesOfPurchase(int $organisationId, string $sourceKind, string $transactionId): Collection
    {
        return $this->selectRows($this->joinedQuery($organisationId))
            ->where('el.source_kind', $sourceKind)
            ->where('el.parent_transaction_id', $transactionId)
            ->orderBy('el.id')
            ->get();
    }

    /**
     * The same rows as {@see self::paginate()} for specific lines, whatever their date.
     *
     * @param  list<ExpenseLineKey>  $lines
     * @return Collection<int, object>
     */
    public function forLines(int $organisationId, array $lines): Collection
    {
        if ($lines === []) {
            return collect();
        }

        return $this->selectRows($this->joinedQuery($organisationId))
            ->where(function ($query) use ($lines): void {
                foreach ($lines as $line) {
                    $query->orWhere(fn ($q) => $q->where('el.source_kind', $line->sourceKind)
                        ->where('el.parent_transaction_id', $line->parentTransactionId)
                        ->where('el.line_item_id', $line->lineItemId));
                }
            })
            ->orderBy('el.occurred_on')
            ->orderBy('el.id')
            ->get();
    }

    private function selectRows(Builder $query): Builder
    {
        return $query->select([
            'el.id',
            'el.source_kind',
            'el.parent_transaction_id',
            'el.line_item_id',
            'el.occurred_on',
            'el.line_amount',
            'el.currency_code',
            'el.account_id',
            'el.account_code',
            'el.description',
            'el.parent_reference',
            'el.parent_contact_id',
            'xt.is_reconciled',
            'xt.status as transaction_status',
            'xt.has_payments',
            'lr.chosen_account_id',
            'xa_chosen.code as chosen_account_code',
            'xa_chosen.name as chosen_account_name',
            'xa.name as account_name',
            'xc_parent.name as parent_contact_name',
            'ltl.contact_id as linked_contact_id',
            'ltl.target_transaction_id as billable_link_target_transaction_id',
            'xc_link.name as linked_contact_name',
            'lr.id as review_id',
            'lr.is_reviewed as is_reviewed',
            'lr.needs_invoicing',
            'lr.selected_contact_id',
            'lr.notes',
            'lr.xero_push_error',
            'lr.xero_note_push_error',
            'xc_sel.name as selected_contact_name',
            'rx_purchase.id as purchase_exemption_id',
            'rx_supplier.id as supplier_exemption_id',
        ]);
    }

    /**
     * Sum of every matching line (not just one page), per currency.
     *
     * @return array<string, string> currency code => amount with two decimals
     */
    public function totalsByCurrency(ExpenseLineReviewListCriteria $criteria): array
    {
        return $this->baseQuery($criteria)
            ->groupBy('el.currency_code')
            ->orderBy('el.currency_code')
            ->selectRaw('el.currency_code, SUM(el.line_amount) as total')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                (string) $row->currency_code => number_format((float) $row->total, 2, '.', ''),
            ])
            ->all();
    }

    private function baseQuery(ExpenseLineReviewListCriteria $c): Builder
    {
        $query = $this->joinedQuery($c->organisationId)
            ->whereBetween('el.occurred_on', [$c->dateFrom, $c->dateTo]);

        if ($c->hasLink === 'yes') {
            $query->whereNotNull('ltl.id');
        } elseif ($c->hasLink === 'no') {
            $query->whereNull('ltl.id');
        }

        if ($c->needsInvoicing === 'yes') {
            $query->where('lr.needs_invoicing', true);
        } elseif ($c->needsInvoicing === 'no') {
            $query->where(function ($q): void {
                $q->whereNull('lr.id')->orWhere('lr.needs_invoicing', false);
            });
        }

        if ($c->reviewed === 'yes') {
            $query->where('lr.is_reviewed', true);
        } elseif ($c->reviewed === 'no') {
            $query->where(function ($q): void {
                $q->whereNull('lr.id')->orWhere('lr.is_reviewed', false);
            });
        }

        if ($c->onlyTransactions !== null) {
            $query->whereIn('el.parent_transaction_id', $c->onlyTransactions);
        }

        if ($c->exceptTransactions !== []) {
            $query->whereNotIn('el.parent_transaction_id', $c->exceptTransactions);
        }

        if ($c->hasFileInXero !== null) {
            $withFile = fn ($q) => $q->select('xf.xero_transaction_id')->from('xero_transactions as xf')
                ->where('xf.organisation_id', $c->organisationId)->where('xf.has_attachments', true);

            if ($c->hasFileInXero) {
                $query->where(fn ($q) => $q->whereIn('el.parent_transaction_id', $withFile)
                    ->orWhereIn('el.parent_transaction_id', $c->alsoTransactions));
            } else {
                $query->whereNotIn('el.parent_transaction_id', $withFile);
            }
        }

        if ($c->receiptNotNeeded === true) {
            $query->where(fn ($q) => $q->whereNotNull('rx_purchase.id')->orWhereNotNull('rx_supplier.id'));
        } elseif ($c->receiptNotNeeded === false) {
            $query->whereNull('rx_purchase.id')->whereNull('rx_supplier.id');
        }

        if ($c->search !== '') {
            TextSearch::whereContains($query, [
                'el.description',
                'el.parent_reference',
                'el.account_code',
                'xc_sel.name',
                'xc_link.name',
                'xc_parent.name',
                'xa.name',
            ], $c->search);
        }

        return $query;
    }

    private function joinedQuery(int $organisationId): Builder
    {
        return DB::table('expense_lines as el')
            ->where('el.organisation_id', $organisationId)
            ->leftJoin('xero_transactions as xt', function ($join): void {
                $join->on('xt.organisation_id', '=', 'el.organisation_id')
                    ->on('xt.xero_transaction_id', '=', 'el.parent_transaction_id');
            })
            ->leftJoin('linked_transaction_lines as ltl', function ($join): void {
                $join->on('ltl.organisation_id', '=', 'el.organisation_id')
                    ->on('ltl.source_transaction_id', '=', 'el.parent_transaction_id')
                    ->on('ltl.source_line_item_id', '=', 'el.line_item_id');
            })
            ->leftJoin('line_reviews as lr', function ($join): void {
                $join->on('lr.organisation_id', '=', 'el.organisation_id')
                    ->on('lr.source_kind', '=', 'el.source_kind')
                    ->on('lr.parent_transaction_id', '=', 'el.parent_transaction_id')
                    ->on('lr.line_item_id', '=', 'el.line_item_id');
            })
            ->leftJoin('xero_contacts as xc_link', function ($join): void {
                $join->on('xc_link.organisation_id', '=', 'el.organisation_id')
                    ->whereColumn('xc_link.xero_contact_id', 'ltl.contact_id');
            })
            ->leftJoin('xero_contacts as xc_sel', function ($join): void {
                $join->on('xc_sel.organisation_id', '=', 'el.organisation_id')
                    ->whereColumn('xc_sel.xero_contact_id', 'lr.selected_contact_id');
            })
            ->leftJoin('xero_contacts as xc_parent', function ($join): void {
                $join->on('xc_parent.organisation_id', '=', 'el.organisation_id')
                    ->whereColumn('xc_parent.xero_contact_id', 'el.parent_contact_id');
            })
            ->leftJoin('receipt_exemptions as rx_purchase', function ($join): void {
                $join->on('rx_purchase.organisation_id', '=', 'el.organisation_id')
                    ->where('rx_purchase.scope', ReceiptExemption::SCOPE_PURCHASE)
                    ->whereColumn('rx_purchase.xero_id', 'el.parent_transaction_id');
            })
            ->leftJoin('receipt_exemptions as rx_supplier', function ($join): void {
                $join->on('rx_supplier.organisation_id', '=', 'el.organisation_id')
                    ->where('rx_supplier.scope', ReceiptExemption::SCOPE_SUPPLIER)
                    ->whereColumn('rx_supplier.xero_id', 'el.parent_contact_id');
            })
            ->leftJoin('xero_accounts as xa', function ($join): void {
                $join->on('xa.organisation_id', '=', 'el.organisation_id')
                    ->whereRaw('el.account_id IS NOT NULL AND LOWER(xa.xero_account_id) = LOWER(el.account_id)');
            })
            ->leftJoin('xero_accounts as xa_chosen', function ($join): void {
                $join->on('xa_chosen.organisation_id', '=', 'el.organisation_id')
                    ->whereColumn('xa_chosen.xero_account_id', 'lr.chosen_account_id');
            });
    }

    private function sortSqlColumn(string $sortColumn): string
    {
        $sortMap = [
            'occurred_on' => 'el.occurred_on',
            'source_kind' => 'el.source_kind',
            'parent_reference' => 'el.parent_reference',
            'account_code' => 'el.account_code',
            'account_name' => 'xa.name',
            'description' => 'el.description',
            'line_amount' => 'el.line_amount',
            'parent_contact_name' => 'xc_parent.name',
            'linked_contact_name' => 'xc_link.name',
            'selected_contact_name' => 'xc_sel.name',
            'notes' => 'lr.notes',
            'is_reviewed' => 'lr.is_reviewed',
        ];

        return $sortMap[$sortColumn] ?? 'el.occurred_on';
    }

    private function sortDirectionSql(string $direction): string
    {
        return $direction === 'asc' ? 'asc' : 'desc';
    }
}
