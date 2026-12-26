<?php

namespace App\Services\Xero;

use App\Exceptions\XeroReauthorizationRequiredException;
use App\Models\ExpenseLine;
use App\Models\LineReview;
use App\Models\LinkedTransactionLine;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\XeroAccount;
use App\Models\XeroContact;
use App\Models\XeroTaxRate;
use App\Models\XeroTransaction;
use App\Services\ExpenseReview\LineReviewUpdater;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class XeroSyncService
{
    /** @var list<string> */
    public function __construct(
        private readonly XeroApiClient $client,
    ) {}

    public function sync(Organisation $organisation, Carbon $dateFrom, Carbon $dateTo, ?int $syncRunId = null): void
    {
        $syncRun = $this->resolveSyncRun($organisation, $dateFrom, $dateTo, $syncRunId);

        try {
            $this->touchSyncStep($syncRun, 'organisation');
            $this->syncOrganisationDetails($organisation);

            $this->touchSyncStep($syncRun, 'accounts');
            $this->syncAccounts($organisation);
            $expenseAccountIds = $this->expenseAccountIds($organisation);

            $this->touchSyncStep($syncRun, 'tax_rates');
            $this->forReceiptMatching($organisation, $syncRun, fn () => $this->syncTaxRates($organisation));

            $this->touchSyncStep($syncRun, 'contacts');
            $this->syncContactsPaged($organisation);

            $this->touchSyncStep($syncRun, 'expense_lines');
            $transactions = $this->replaceExpenseLinesForRange($organisation, $dateFrom, $dateTo, $expenseAccountIds);
            $this->forReceiptMatching($organisation, $syncRun, fn () => DB::transaction(
                fn () => $this->mirrorTransactions($organisation, $dateFrom, $dateTo, $transactions)
            ));

            $this->touchSyncStep($syncRun, 'linked_transactions');
            $this->replaceLinkedTransactionLines($organisation);

            $organisation->last_synced_at = now();
            $organisation->save();

            $syncRun->update([
                'status' => SyncRun::STATUS_COMPLETED,
                'finished_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('Xero sync failed', [
                'organisation_id' => $organisation->id,
                'sync_run_id' => $syncRun->id,
                'exception' => $e,
            ]);
            $userMessage = match (true) {
                $e instanceof XeroReauthorizationRequiredException => __('The Xero connection has expired or was revoked. An organisation admin needs to reconnect Xero from the dashboard.'),
                config('app.debug') => $e->getMessage(),
                default => __('Sync failed. Please try again or contact support.'),
            };
            $syncRun->update([
                'status' => SyncRun::STATUS_FAILED,
                'finished_at' => now(),
                'error_message' => Str::limit($userMessage, 60000),
            ]);

            throw $e;
        }
    }

    private function resolveSyncRun(Organisation $organisation, Carbon $dateFrom, Carbon $dateTo, ?int $syncRunId): SyncRun
    {
        if ($syncRunId === null) {
            return SyncRun::withoutGlobalScopes()->create([
                'organisation_id' => $organisation->id,
                'status' => SyncRun::STATUS_RUNNING,
                'started_at' => now(),
                'date_from' => $dateFrom->toDateString(),
                'date_to' => $dateTo->toDateString(),
            ]);
        }

        $syncRun = SyncRun::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->whereKey($syncRunId)
            ->firstOrFail();

        if ($syncRun->status !== SyncRun::STATUS_QUEUED) {
            Log::warning('Xero sync run was not queued; refusing to reuse', [
                'organisation_id' => $organisation->id,
                'sync_run_id' => $syncRunId,
                'status' => $syncRun->status,
            ]);
            throw new \RuntimeException('Sync run is not in queued state.');
        }

        // Only while still queued: a new sync request may have given up on this run since it was read above.
        $started = SyncRun::withoutGlobalScopes()
            ->whereKey($syncRun->id)
            ->where('status', SyncRun::STATUS_QUEUED)
            ->update([
                'status' => SyncRun::STATUS_RUNNING,
                'started_at' => now(),
                'date_from' => $dateFrom->toDateString(),
                'date_to' => $dateTo->toDateString(),
            ]);
        if ($started === 0) {
            throw new \RuntimeException('Sync run is not in queued state.');
        }
        $syncRun->refresh();

        return $syncRun;
    }

    private function touchSyncStep(SyncRun $syncRun, string $step): void
    {
        $syncRun->update([
            'meta' => array_merge($syncRun->meta ?? [], ['step' => $step]),
        ]);
        $syncRun->refresh();
    }

    /**
     * Data only receipt matching needs. Its failure is recorded on the run and must not stop the expense
     * review from refreshing. A lost connection to Xero still fails the sync, so it asks to reconnect.
     */
    private function forReceiptMatching(Organisation $organisation, SyncRun $syncRun, Closure $work): void
    {
        try {
            $work();
        } catch (XeroReauthorizationRequiredException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('Xero data for receipt matching could not be updated', [
                'organisation_id' => $organisation->id,
                'sync_run_id' => $syncRun->id,
                'exception' => $e,
            ]);
            $syncRun->update(['meta' => [...($syncRun->meta ?? []), SyncRun::META_MATCHING_FAILED => true]]);
        }
    }

    /**
     * Store the ShortCode (for deep links) and BaseCurrency (fallback for transactions without a currency).
     */
    private function syncOrganisationDetails(Organisation $organisation): void
    {
        try {
            $json = $this->client->get($organisation, 'Organisation');
            $list = $json['Organisations'] ?? [];
            if (! is_array($list) || $list === []) {
                return;
            }
            $first = $list[0] ?? null;
            if (! is_array($first)) {
                return;
            }
            $shortCode = $first['ShortCode'] ?? null;
            if (is_string($shortCode) && $shortCode !== '') {
                $organisation->xero_short_code = $shortCode;
            }
            $baseCurrency = $first['BaseCurrency'] ?? null;
            if (is_string($baseCurrency) && strlen($baseCurrency) === 3) {
                $organisation->base_currency = strtoupper($baseCurrency);
            }
            $organisation->save();
        } catch (Throwable $e) {
            Log::warning('Xero organisation details sync skipped', [
                'organisation_id' => $organisation->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function expenseAccountIds(Organisation $organisation): array
    {
        return XeroAccount::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->whereIn('type', XeroAccount::EXPENSE_TYPES)
            ->pluck('xero_account_id')
            ->map(fn (string $id) => strtolower($id))
            ->all();
    }

    private function syncAccounts(Organisation $organisation): void
    {
        $json = $this->client->get($organisation, 'Accounts');
        $accounts = $json['Accounts'] ?? [];
        $rows = [];
        foreach ($accounts as $acc) {
            $id = $acc['AccountID'] ?? null;
            if (! $id) {
                continue;
            }
            $rows[] = [
                'organisation_id' => $organisation->id,
                'xero_account_id' => $id,
                'code' => $acc['Code'] ?? null,
                'name' => $acc['Name'] ?? null,
                'type' => $acc['Type'] ?? null,
                'tax_type' => $acc['TaxType'] ?? null,
                'is_archived' => ($acc['Status'] ?? null) === 'ARCHIVED',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::transaction(function () use ($organisation, $rows): void {
            XeroAccount::withoutGlobalScopes()->where('organisation_id', $organisation->id)->delete();
            foreach (array_chunk($rows, 250) as $chunk) {
                XeroAccount::withoutGlobalScopes()->insert($chunk);
            }
        });
    }

    private function syncTaxRates(Organisation $organisation): void
    {
        $json = $this->client->get($organisation, 'TaxRates');
        $rows = [];
        foreach ($json['TaxRates'] ?? [] as $rate) {
            $type = $rate['TaxType'] ?? null;
            if (! $type) {
                continue;
            }
            $rows[$type] = [
                'organisation_id' => $organisation->id,
                'tax_type' => (string) $type,
                'name' => Str::limit((string) ($rate['Name'] ?? $type), 250),
                'effective_rate' => isset($rate['EffectiveRate']) ? (float) $rate['EffectiveRate'] : null,
                'components' => json_encode(array_values($rate['TaxComponents'] ?? [])),
                'status' => $rate['Status'] ?? null,
                'applies_to_expenses' => filter_var($rate['CanApplyToExpenses'] ?? false, FILTER_VALIDATE_BOOL),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::transaction(function () use ($organisation, $rows): void {
            XeroTaxRate::withoutGlobalScopes()->where('organisation_id', $organisation->id)->delete();
            foreach (array_chunk(array_values($rows), 250) as $chunk) {
                XeroTaxRate::withoutGlobalScopes()->insert($chunk);
            }
        });
    }

    private function syncContactsPaged(Organisation $organisation): void
    {
        $rows = [];
        for ($page = 1; ; $page++) {
            // Xero omits ARCHIVED contacts unless asked; we keep them so existing links still show a name.
            $json = $this->client->get($organisation, 'Contacts', ['page' => $page, 'includeArchived' => 'true']);
            $contacts = $json['Contacts'] ?? [];
            if (count($contacts) === 0) {
                break;
            }
            foreach ($contacts as $c) {
                $id = $c['ContactID'] ?? null;
                if (! $id) {
                    continue;
                }
                $rows[] = [
                    'organisation_id' => $organisation->id,
                    'xero_contact_id' => $id,
                    'name' => $c['Name'] ?? 'Unnamed',
                    // Archived contacts are kept so existing links still show a name, but hidden from the picker.
                    'is_archived' => isset($c['ContactStatus']) && $c['ContactStatus'] !== 'ACTIVE',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        DB::transaction(function () use ($organisation, $rows): void {
            XeroContact::withoutGlobalScopes()->where('organisation_id', $organisation->id)->delete();
            foreach (array_chunk($rows, 250) as $chunk) {
                XeroContact::withoutGlobalScopes()->insert($chunk);
            }
        });
    }

    /**
     * @param  list<string>  $expenseAccountIds
     * @return array<string, array<string, mixed>> Every transaction fetched, keyed by Xero ID
     */
    private function replaceExpenseLinesForRange(
        Organisation $organisation,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $expenseAccountIds,
    ): array {
        // Fetch everything before deleting so a failed Xero call leaves existing lines intact.
        $rows = [];
        $transactions = [];
        $this->collectSpendLines($organisation, $dateFrom, $dateTo, $expenseAccountIds, $rows, $transactions);
        $this->collectBillLines($organisation, $dateFrom, $dateTo, $expenseAccountIds, $rows, $transactions);

        DB::transaction(function () use ($organisation, $dateFrom, $dateTo, $rows): void {
            ExpenseLine::withoutGlobalScopes()
                ->where('organisation_id', $organisation->id)
                ->whereBetween('occurred_on', [$dateFrom->toDateString(), $dateTo->toDateString()])
                ->delete();

            foreach (array_chunk($rows, 250) as $chunk) {
                ExpenseLine::withoutGlobalScopes()->insert($chunk);
            }
        });

        return $transactions;
    }

    /**
     * @param  list<string>  $expenseAccountIds
     * @param  list<array<string, mixed>>  $rows
     */
    private function collectSpendLines(
        Organisation $organisation,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $expenseAccountIds,
        array &$rows,
        array &$transactions,
    ): void {
        $where = $this->bankTransactionsSpendWhere($dateFrom, $dateTo);

        for ($page = 1; ; $page++) {
            $json = $this->client->get($organisation, 'BankTransactions', [
                'page' => $page,
                'where' => $where,
            ]);
            $list = $json['BankTransactions'] ?? [];
            if (count($list) === 0) {
                break;
            }
            foreach ($list as $bt) {
                $parentId = $bt['BankTransactionID'] ?? null;
                if (! $parentId) {
                    continue;
                }
                $date = isset($bt['Date']) ? $this->parseXeroDate($bt['Date'])->toDateString() : $dateFrom->toDateString();
                $currency = $bt['CurrencyCode'] ?? $this->fallbackCurrency($organisation);
                $reference = $bt['Reference'] ?? ($bt['BankAccount']['Name'] ?? null);
                $lineItems = $bt['LineItems'] ?? [];
                // Every transaction is kept for matching, before lines are filtered to expense accounts.
                // Its own reference only: the bank account name used for display would confuse matching.
                $transactions[(string) $parentId] = $this->transactionRow(
                    $organisation, $bt, (string) $parentId, ExpenseLine::SOURCE_SPEND, $date, (string) $currency, $bt['Reference'] ?? null,
                );
                $parentContactId = $this->parentContactIdFromXeroContact(
                    isset($bt['Contact']) && is_array($bt['Contact']) ? $bt['Contact'] : null
                );
                $this->appendExpenseLines(
                    $organisation,
                    $lineItems,
                    (string) $parentId,
                    $date,
                    (string) $currency,
                    $reference ? (string) $reference : null,
                    $expenseAccountIds,
                    ExpenseLine::SOURCE_SPEND,
                    $parentContactId,
                    $rows
                );
            }
        }
    }

    /**
     * @param  list<string>  $expenseAccountIds
     * @param  list<array<string, mixed>>  $rows
     */
    private function collectBillLines(
        Organisation $organisation,
        Carbon $dateFrom,
        Carbon $dateTo,
        array $expenseAccountIds,
        array &$rows,
        array &$transactions,
    ): void {
        $where = $this->invoicesAccpayWhere($dateFrom, $dateTo);

        for ($page = 1; ; $page++) {
            $json = $this->client->get($organisation, 'Invoices', [
                'page' => $page,
                'where' => $where,
            ]);
            $list = $json['Invoices'] ?? [];
            if (count($list) === 0) {
                break;
            }
            foreach ($list as $inv) {
                $parentId = $inv['InvoiceID'] ?? null;
                if (! $parentId) {
                    continue;
                }
                $status = isset($inv['Status']) ? (string) $inv['Status'] : '';
                if ($status === 'DELETED' || $status === 'VOIDED') {
                    continue;
                }
                $date = isset($inv['Date']) ? $this->parseXeroDate($inv['Date'])->toDateString() : $dateFrom->toDateString();
                $currency = $inv['CurrencyCode'] ?? $this->fallbackCurrency($organisation);
                $reference = $inv['InvoiceNumber'] ?? null;
                $lineItems = $inv['LineItems'] ?? [];
                $transactions[(string) $parentId] = $this->transactionRow(
                    $organisation, $inv, (string) $parentId, ExpenseLine::SOURCE_BILL, $date, (string) $currency, $reference,
                );
                $parentContactId = $this->parentContactIdFromXeroContact(
                    isset($inv['Contact']) && is_array($inv['Contact']) ? $inv['Contact'] : null
                );
                $this->appendExpenseLines(
                    $organisation,
                    $lineItems,
                    (string) $parentId,
                    $date,
                    (string) $currency,
                    $reference ? (string) $reference : null,
                    $expenseAccountIds,
                    ExpenseLine::SOURCE_BILL,
                    $parentContactId,
                    $rows
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $source  A bank transaction or invoice from Xero
     * @return array<string, mixed>
     */
    private function transactionRow(
        Organisation $organisation,
        array $source,
        string $id,
        string $sourceKind,
        string $date,
        string $currency,
        mixed $reference,
    ): array {
        $contact = $source['Contact']['ContactID'] ?? null;
        $updated = $source['UpdatedDateUTC'] ?? null;

        return [
            'organisation_id' => $organisation->id,
            'xero_transaction_id' => $id,
            'source_kind' => $sourceKind,
            'occurred_on' => $date,
            'total' => (float) ($source['Total'] ?? 0),
            'total_tax' => isset($source['TotalTax']) ? (float) $source['TotalTax'] : null,
            'currency_code' => $currency,
            'xero_contact_id' => $contact ? (string) $contact : null,
            'reference' => $reference !== null && $reference !== '' ? Str::limit((string) $reference, 490) : null,
            'status' => $source['Status'] ?? null,
            'has_attachments' => filter_var($source['HasAttachments'] ?? false, FILTER_VALIDATE_BOOL),
            'is_reconciled' => isset($source['IsReconciled']) ? filter_var($source['IsReconciled'], FILTER_VALIDATE_BOOL) : null,
            'has_payments' => $this->hasPayments($sourceKind, $source),
            'xero_updated_at' => $this->updatedAt($updated),
            'removed_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /**
     * Whether money has been applied to a bill. Null when Xero didn't say, and for spend money.
     *
     * @param  array<string, mixed>  $source
     */
    private function hasPayments(string $sourceKind, array $source): ?bool
    {
        if ($sourceKind !== ExpenseLine::SOURCE_BILL || ! isset($source['AmountPaid'])) {
            return null;
        }

        return (float) $source['AmountPaid'] > 0
            || ! empty($source['Payments'])
            || ! empty($source['Prepayments'])
            || ! empty($source['Overpayments']);
    }

    /** Only informational, so an unreadable value must not stop the sync. */
    private function updatedAt(mixed $value): ?string
    {
        try {
            return $value ? $this->parseXeroDate($value)->utc()->toDateTimeString() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Update the local copy by Xero ID. A row dated in the synced range that Xero no longer returns was
     * deleted or voided there (or moved out of the range, in which case the sync that covers it restores it).
     *
     * @param  array<string, array<string, mixed>>  $transactions  Keyed by Xero ID
     */
    private function mirrorTransactions(Organisation $organisation, Carbon $dateFrom, Carbon $dateTo, array $transactions): void
    {
        $inRange = XeroTransaction::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->current()
            ->whereDate('occurred_on', '>=', $dateFrom->toDateString())
            ->whereDate('occurred_on', '<=', $dateTo->toDateString())
            ->pluck('xero_transaction_id', 'id');

        $gone = $inRange->reject(fn (string $id) => isset($transactions[$id]))->keys();

        foreach ($gone->chunk(500) as $ids) {
            XeroTransaction::withoutGlobalScopes()->whereKey($ids->all())->update(['removed_at' => now()]);
        }

        foreach (array_chunk(array_values($transactions), 250) as $chunk) {
            XeroTransaction::withoutGlobalScopes()->upsert(
                $chunk,
                ['organisation_id', 'xero_transaction_id'],
                [
                    'source_kind', 'occurred_on', 'total', 'total_tax', 'currency_code', 'xero_contact_id', 'reference',
                    'status', 'has_attachments', 'is_reconciled', 'has_payments', 'xero_updated_at', 'removed_at', 'updated_at',
                ],
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lineItems
     * @param  list<string>  $expenseAccountIds
     * @param  list<array<string, mixed>>  $rows
     */
    private function appendExpenseLines(
        Organisation $organisation,
        array $lineItems,
        string $parentId,
        string $date,
        string $currency,
        ?string $reference,
        array $expenseAccountIds,
        string $sourceKind,
        ?string $parentContactId,
        array &$rows,
    ): void {
        foreach ($lineItems as $item) {
            $lineId = $this->lineItemId($item);
            if (! $lineId) {
                continue;
            }
            $accountId = $item['AccountID'] ?? null;
            $normId = $accountId ? strtolower((string) $accountId) : null;
            if ($normId === null || ! in_array($normId, $expenseAccountIds, true)) {
                continue;
            }
            $rows[] = [
                'organisation_id' => $organisation->id,
                'source_kind' => $sourceKind,
                'parent_transaction_id' => $parentId,
                'line_item_id' => $lineId,
                'occurred_on' => $date,
                'line_amount' => (float) ($item['LineAmount'] ?? 0),
                'currency_code' => $currency,
                'account_id' => $accountId,
                'account_code' => $item['AccountCode'] ?? null,
                'description' => isset($item['Description']) ? Str::limit((string) $item['Description'], 2000) : null,
                'parent_reference' => $reference ? Str::limit($reference, 500) : null,
                'parent_contact_id' => $parentContactId,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
    }

    /**
     * Xero normally sends CurrencyCode on every transaction; when it does not, use the organisation's base
     * currency. USD is only a last resort for organisations whose details have never synced.
     */
    private function fallbackCurrency(Organisation $organisation): string
    {
        return $organisation->base_currency ?: 'USD';
    }

    /**
     * @param  array<string, mixed>|null  $contact
     */
    private function parentContactIdFromXeroContact(?array $contact): ?string
    {
        if ($contact === null) {
            return null;
        }
        $id = $contact['ContactID'] ?? null;

        return $id ? (string) $id : null;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function lineItemId(array $item): ?string
    {
        $id = $item['LineItemID'] ?? $item['LineItemId'] ?? null;

        return $id ? (string) $id : null;
    }

    /**
     * Xero bank transactions are AUTHORISED or DELETED; exclude deleted from sync and UI.
     *
     * @see https://developer.xero.com/documentation/api/accounting/banktransactions
     */
    private function bankTransactionsSpendWhere(Carbon $dateFrom, Carbon $dateTo): string
    {
        return 'Type=="SPEND"&&Status=="AUTHORISED"&&'.$this->xeroDateWhere($dateFrom, $dateTo);
    }

    /**
     * ACCPAY invoices: include normal lifecycle statuses; omit DELETED and VOIDED per Xero invoice statuses.
     *
     * @see https://developer.xero.com/documentation/api/accounting/invoices
     */
    private function invoicesAccpayWhere(Carbon $dateFrom, Carbon $dateTo): string
    {
        $statuses = '(Status=="DRAFT"||Status=="SUBMITTED"||Status=="AUTHORISED"||Status=="PAID")';

        return 'Type=="ACCPAY"&&'.$statuses.'&&'.$this->xeroDateWhere($dateFrom, $dateTo);
    }

    private function xeroDateWhere(Carbon $from, Carbon $to): string
    {
        return sprintf(
            'Date>=DateTime(%s)&&Date<=DateTime(%s)',
            $from->format('Y,m,d'),
            $to->format('Y,m,d')
        );
    }

    /**
     * Xero sometimes returns JSON dates as Microsoft-style "/Date(1768608000000+0000)/" strings.
     */
    private function parseXeroDate(mixed $value): Carbon
    {
        $value = trim(is_string($value) ? $value : (string) $value);

        if (preg_match('#^/Date\((\d+)([+-]\d+)?\)/$#', $value, $m)) {
            return Carbon::createFromTimestampMs((int) $m[1]);
        }

        return Carbon::parse($value);
    }

    /**
     * After sending a line's review to Xero, re-fetch the billable links of its transaction and replace only
     * those local rows, instead of re-downloading every link in the organisation.
     *
     * Only this line's review is updated from them. Other lines may have changes still waiting to be sent.
     *
     * @param  LineReview  $pushed  as it was when it was sent
     */
    public function refreshLinksAfterPush(Organisation $organisation, LineReview $pushed): void
    {
        $sourceTransactionId = $pushed->parent_transaction_id;
        $rows = $this->fetchLinkedTransactionRows($organisation, ['SourceTransactionID' => $sourceTransactionId]);

        DB::transaction(function () use ($organisation, $sourceTransactionId, $rows): void {
            LinkedTransactionLine::withoutGlobalScopes()
                ->where('organisation_id', $organisation->id)
                ->where('source_transaction_id', $sourceTransactionId)
                ->delete();
            foreach (array_chunk($rows, 250) as $chunk) {
                LinkedTransactionLine::withoutGlobalScopes()->insert($chunk);
            }
        });

        DB::transaction(function () use ($organisation, $pushed): void {
            $this->lockLineReviews($organisation);

            if ($pushed->finishInvoicingPush()) {
                $this->reconcileLineReviews($organisation, $pushed);
            }
        });
    }

    private function replaceLinkedTransactionLines(Organisation $organisation): void
    {
        // Fetch everything before deleting so a failed Xero call keeps existing links (and the
        // invoiced-line locks that depend on them) in place.
        $rows = $this->fetchLinkedTransactionRows($organisation);

        DB::transaction(function () use ($organisation, $rows): void {
            LinkedTransactionLine::withoutGlobalScopes()->where('organisation_id', $organisation->id)->delete();
            foreach (array_chunk($rows, 250) as $chunk) {
                LinkedTransactionLine::withoutGlobalScopes()->insert($chunk);
            }
        });

        $this->reconcileLineReviewInvoiceFlagsFromLinkedTransactions($organisation);
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<array<string, mixed>>
     */
    private function fetchLinkedTransactionRows(Organisation $organisation, array $filters = []): array
    {
        $rows = [];
        for ($page = 1; ; $page++) {
            $json = $this->client->get($organisation, 'LinkedTransactions', [...$filters, 'page' => $page]);
            $list = $json['LinkedTransactions'] ?? [];
            if (count($list) === 0) {
                break;
            }
            foreach ($list as $lt) {
                $linkId = $lt['LinkedTransactionID'] ?? null;
                $st = $lt['SourceTransactionID'] ?? null;
                $sl = $lt['SourceLineItemID'] ?? null;
                if (! $linkId || ! $st || ! $sl) {
                    continue;
                }
                $contact = $lt['ContactID'] ?? null;
                $targetTx = $lt['TargetTransactionID'] ?? null;
                $targetLine = $lt['TargetLineItemID'] ?? null;
                $rows[] = [
                    'organisation_id' => $organisation->id,
                    'xero_linked_transaction_id' => (string) $linkId,
                    'source_transaction_id' => (string) $st,
                    'source_line_item_id' => (string) $sl,
                    'contact_id' => $contact !== null && $contact !== '' ? (string) $contact : null,
                    'target_transaction_id' => $targetTx !== null && $targetTx !== '' ? (string) $targetTx : null,
                    'target_line_item_id' => $targetLine !== null && $targetLine !== '' ? (string) $targetLine : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            // Xero pages hold 100 records; a short page is the last one, so skip the extra empty request.
            if (count($list) < 100) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Set needs_invoicing (and invoice-to contact) from Xero billable links.
     * Open links (no target invoice): needs_invoicing true when a customer contact is set, unless the line has
     * an invoicing change still waiting to be sent to Xero.
     * Allocated links (TargetTransactionID present): needs_invoicing false; contact from link when present.
     * On duplicate key, only needs_invoicing, selected_contact_id, and updated_at are updated so existing
     * notes, is_reviewed, and reviewed_at (when a person last edited the line) are preserved.
     */
    public function reconcileLineReviewInvoiceFlagsFromLinkedTransactions(Organisation $organisation): void
    {
        DB::transaction(function () use ($organisation): void {
            $this->lockLineReviews($organisation);
            $this->reconcileLineReviews($organisation);
        });
    }

    /**
     * The lock {@see LineReviewUpdater::exclusively()} takes, so nothing here lands between a
     * person's change being checked and being saved.
     */
    private function lockLineReviews(Organisation $organisation): void
    {
        Organisation::query()->whereKey($organisation->id)->lockForUpdate()->value('id');
    }

    private function reconcileLineReviews(Organisation $organisation, ?LineReview $only = null): void
    {
        $this->upsertLineReviewsForOpenBillableLinks($organisation, $only);
        $this->upsertLineReviewsForAllocatedBillableLinks($organisation, $only);
        $this->clearLineReviewsWhoseBillableLinkWasRemoved($organisation, $only);
    }

    /**
     * A review that recorded a Xero link which no longer exists locally had its link removed in
     * Xero: clear needs_invoicing so the line stops showing as pending. Reviews with no recorded
     * link (the user ticked Invoice? and the push hasn't created one yet) are left alone.
     */
    private function clearLineReviewsWhoseBillableLinkWasRemoved(Organisation $organisation, ?LineReview $only): void
    {
        LineReview::withoutGlobalScopes()
            ->where('line_reviews.organisation_id', $organisation->id)
            ->when($only !== null, fn ($q) => $q->whereKey($only->id))
            ->whereNotNull('line_reviews.xero_billable_link_id')
            ->where(fn ($q) => $q->whereNull('line_reviews.invoicing_push_pending_at')
                ->orWhere('line_reviews.invoicing_push_pending_at', '<', now()->subMinutes(LineReview::PUSH_PENDING_MINUTES)))
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('linked_transaction_lines as ltl')
                    ->whereColumn('ltl.organisation_id', 'line_reviews.organisation_id')
                    ->whereColumn('ltl.source_transaction_id', 'line_reviews.parent_transaction_id')
                    ->whereColumn('ltl.source_line_item_id', 'line_reviews.line_item_id');
            })
            ->update([
                'needs_invoicing' => false,
                'xero_billable_link_id' => null,
                'updated_at' => now(),
            ]);
    }

    private function upsertLineReviewsForOpenBillableLinks(Organisation $organisation, ?LineReview $only): void
    {
        $pairs = DB::table('expense_lines as el')
            ->join('linked_transaction_lines as ltl', function ($join): void {
                $join->on('ltl.organisation_id', '=', 'el.organisation_id')
                    ->on('ltl.source_transaction_id', '=', 'el.parent_transaction_id')
                    ->on('ltl.source_line_item_id', '=', 'el.line_item_id');
            })
            ->where('el.organisation_id', $organisation->id)
            ->when($only !== null, fn ($q) => $q->where('el.source_kind', $only->source_kind)
                ->where('el.parent_transaction_id', $only->parent_transaction_id)
                ->where('el.line_item_id', $only->line_item_id))
            ->whereNotNull('ltl.contact_id')
            ->whereNull('ltl.target_transaction_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('line_reviews as lr')
                ->whereColumn('lr.organisation_id', 'el.organisation_id')
                ->whereColumn('lr.source_kind', 'el.source_kind')
                ->whereColumn('lr.parent_transaction_id', 'el.parent_transaction_id')
                ->whereColumn('lr.line_item_id', 'el.line_item_id')
                ->where('lr.invoicing_push_pending_at', '>=', now()->subMinutes(LineReview::PUSH_PENDING_MINUTES)))
            ->select([
                'el.organisation_id',
                'el.source_kind',
                'el.parent_transaction_id',
                'el.line_item_id',
                'ltl.contact_id',
                'ltl.xero_linked_transaction_id',
            ])
            ->distinct()
            ->get();

        if ($pairs->isEmpty()) {
            return;
        }

        $now = now();
        $payload = [];
        foreach ($pairs as $row) {
            $payload[] = [
                'organisation_id' => (int) $row->organisation_id,
                'source_kind' => (string) $row->source_kind,
                'parent_transaction_id' => (string) $row->parent_transaction_id,
                'line_item_id' => (string) $row->line_item_id,
                'needs_invoicing' => true,
                'selected_contact_id' => (string) $row->contact_id,
                'xero_billable_link_id' => (string) $row->xero_linked_transaction_id,
                'is_reviewed' => false,
                'notes' => null,
                'user_id' => null,
                'xero_last_pushed_notes' => null,
                'xero_push_error' => null,
                'reviewed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($payload, 250) as $chunk) {
            LineReview::withoutGlobalScopes()->upsert(
                $chunk,
                ['organisation_id', 'source_kind', 'parent_transaction_id', 'line_item_id'],
                ['needs_invoicing', 'selected_contact_id', 'xero_billable_link_id', 'updated_at'],
            );
        }
    }

    private function upsertLineReviewsForAllocatedBillableLinks(Organisation $organisation, ?LineReview $only): void
    {
        $pairs = DB::table('expense_lines as el')
            ->join('linked_transaction_lines as ltl', function ($join): void {
                $join->on('ltl.organisation_id', '=', 'el.organisation_id')
                    ->on('ltl.source_transaction_id', '=', 'el.parent_transaction_id')
                    ->on('ltl.source_line_item_id', '=', 'el.line_item_id');
            })
            ->where('el.organisation_id', $organisation->id)
            ->when($only !== null, fn ($q) => $q->where('el.source_kind', $only->source_kind)
                ->where('el.parent_transaction_id', $only->parent_transaction_id)
                ->where('el.line_item_id', $only->line_item_id))
            ->whereNotNull('ltl.target_transaction_id')
            ->select([
                'el.organisation_id',
                'el.source_kind',
                'el.parent_transaction_id',
                'el.line_item_id',
                'ltl.contact_id',
                'ltl.xero_linked_transaction_id',
            ])
            ->distinct()
            ->get();

        if ($pairs->isEmpty()) {
            return;
        }

        $now = now();
        $payload = [];
        foreach ($pairs as $row) {
            $contactId = $row->contact_id !== null && $row->contact_id !== '' ? (string) $row->contact_id : null;
            $payload[] = [
                'organisation_id' => (int) $row->organisation_id,
                'source_kind' => (string) $row->source_kind,
                'parent_transaction_id' => (string) $row->parent_transaction_id,
                'line_item_id' => (string) $row->line_item_id,
                'needs_invoicing' => false,
                'selected_contact_id' => $contactId,
                'xero_billable_link_id' => (string) $row->xero_linked_transaction_id,
                'is_reviewed' => false,
                'notes' => null,
                'user_id' => null,
                'xero_last_pushed_notes' => null,
                'xero_push_error' => null,
                'reviewed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($payload, 250) as $chunk) {
            LineReview::withoutGlobalScopes()->upsert(
                $chunk,
                ['organisation_id', 'source_kind', 'parent_transaction_id', 'line_item_id'],
                ['needs_invoicing', 'selected_contact_id', 'xero_billable_link_id', 'updated_at'],
            );
        }
    }
}
