<?php

namespace App\Services\ExpenseReview;

use App\Enums\LineReviewPush;
use App\Jobs\PushLineReviewToXeroJob;
use App\Models\ExpenseLine;
use App\Models\LineReview;
use App\Models\LinkedTransactionLine;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroAccount;
use App\Models\XeroContact;
use App\Models\XeroTransaction;
use App\Support\ExpenseLineKey;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every change a person makes to a line review, from the web page or an AI assistant, goes through here.
 *
 * Callers must authorize the user for the organisation first, and pass lines returned by
 * {@see self::existingLines()} so an update can only touch that organisation's expense lines.
 */
class LineReviewUpdater
{
    public const MAX_NOTES_LENGTH = 4096;

    public const MAX_LINES = 100;

    /**
     * Run the callback in a transaction that no other line review change in the organisation can overlap, so
     * what it reads still holds when it writes. Every change below takes the same lock.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function exclusively(Organisation $organisation, Closure $callback): mixed
    {
        return DB::transaction(function () use ($organisation, $callback): mixed {
            Organisation::query()->whereKey($organisation->id)->lockForUpdate()->value('id');

            return $callback();
        });
    }

    /**
     * The given lines that exist in this organisation. Unknown lines are left out.
     *
     * @param  list<ExpenseLineKey>  $lines
     * @return list<ExpenseLineKey>
     */
    public function existingLines(Organisation $organisation, array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        return ExpenseLine::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->where(function ($q) use ($lines): void {
                foreach ($lines as $line) {
                    $q->orWhere(fn ($w) => $w->where('source_kind', $line->sourceKind)
                        ->where('parent_transaction_id', $line->parentTransactionId)
                        ->where('line_item_id', $line->lineItemId));
                }
            })
            ->get(['source_kind', 'parent_transaction_id', 'line_item_id'])
            ->map(fn (ExpenseLine $row): ExpenseLineKey => ExpenseLineKey::fromRow($row))
            ->values()
            ->all();
    }

    /**
     * Local only: reviewed state is never sent to Xero.
     *
     * @param  list<ExpenseLineKey>  $lines
     */
    public function setReviewed(Organisation $organisation, User $user, array $lines, bool $value): void
    {
        $this->exclusively($organisation, function () use ($organisation, $user, $lines, $value): void {
            foreach ($lines as $line) {
                $this->save($organisation, $user, $line, ['is_reviewed' => $value]);
            }
        });
    }

    /**
     * Change the invoice flag, the customer to invoice, or both, and queue one push to Xero per line.
     * Lines already on a sales invoice in Xero are skipped.
     *
     * @param  list<ExpenseLineKey>  $lines
     * @param  array{needs_invoicing?: bool, selected_contact_id?: ?string}  $changes  contact ids must pass {@see self::contactExists()} first
     * @param  ?LineReviewPush  $only  send only this part to Xero, not everything pending on the line
     * @return array{updated: list<ExpenseLineKey>, skipped: list<ExpenseLineKey>}
     */
    public function updateInvoicing(Organisation $organisation, User $user, array $lines, array $changes, ?LineReviewPush $only = null): array
    {
        return $this->exclusively($organisation, fn (): array => $this->applyInvoicing($organisation, $user, $lines, $changes, $only));
    }

    /**
     * @param  list<ExpenseLineKey>  $lines
     * @param  array{needs_invoicing?: bool, selected_contact_id?: ?string}  $changes
     * @return array{updated: list<ExpenseLineKey>, skipped: list<ExpenseLineKey>}
     */
    private function applyInvoicing(Organisation $organisation, User $user, array $lines, array $changes, ?LineReviewPush $only): array
    {
        $updated = [];
        $skipped = [];

        // Ticking starts a new link request; forget any link recorded from Xero so a sync
        // that runs before the push doesn't treat the missing link as removed in Xero.
        if ($changes['needs_invoicing'] ?? false) {
            $changes['xero_billable_link_id'] = null;
        }

        // Until it is sent, a sync would put back what Xero still has.
        $changes['invoicing_push_pending_at'] = now();

        foreach ($lines as $line) {
            if ($this->isInvoicedInXero($organisation, $line)) {
                $skipped[] = $line;

                continue;
            }

            $this->save($organisation, $user, $line, [...$changes, 'invoicing_push_token' => (string) Str::uuid()]);
            $this->queuePush($organisation, $line, $only);
            $updated[] = $line;
        }

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Local only: the chosen account is not sent to Xero. Choosing the line's current account, or null,
     * clears the choice.
     *
     * @param  ?string  $accountId  must be one of {@see self::selectableAccounts()}
     * @return bool false when the purchase is locked and nothing changed
     */
    public function setAccount(Organisation $organisation, User $user, ExpenseLineKey $line, ?string $accountId): bool
    {
        return $this->exclusively($organisation, function () use ($organisation, $user, $line, $accountId): bool {
            if ($this->recodingLockReason($organisation, $line) !== null) {
                return false;
            }

            $current = ExpenseLine::withoutGlobalScopes()
                ->where('organisation_id', $organisation->id)
                ->where('source_kind', $line->sourceKind)
                ->where('parent_transaction_id', $line->parentTransactionId)
                ->where('line_item_id', $line->lineItemId)
                ->value('account_id');

            if ($accountId !== null && strcasecmp($accountId, (string) $current) === 0) {
                $accountId = null;
            }

            $this->save($organisation, $user, $line, ['chosen_account_id' => $accountId]);

            return true;
        });
    }

    public function recodingLockReason(Organisation $organisation, ExpenseLineKey $line): ?string
    {
        $transaction = XeroTransaction::withoutGlobalScopes()
            ->current()
            ->where('organisation_id', $organisation->id)
            ->where('xero_transaction_id', $line->parentTransactionId)
            ->first();

        return RecodingLock::reason($line->sourceKind, $transaction?->is_reconciled, $transaction?->status, $transaction?->has_payments);
    }

    /**
     * Expense accounts a line can be coded to.
     *
     * @return Collection<int, XeroAccount>
     */
    public function selectableAccounts(Organisation $organisation): Collection
    {
        return XeroAccount::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->whereIn('type', XeroAccount::EXPENSE_TYPES)
            ->where('is_archived', false)
            ->orderBy('code')
            ->orderBy('name')
            ->get(['xero_account_id', 'code', 'name']);
    }

    /**
     * Notes are appended to the parent transaction's history in Xero, where they cannot be removed.
     *
     * @param  ?LineReviewPush  $only  send only this part to Xero, not everything pending on the line
     */
    public function setNotes(Organisation $organisation, User $user, ExpenseLineKey $line, string $notes, ?LineReviewPush $only = null): void
    {
        $this->exclusively($organisation, function () use ($organisation, $user, $line, $notes, $only): void {
            $this->save($organisation, $user, $line, ['notes' => $notes !== '' ? $notes : null]);
            $this->queuePush($organisation, $line, $only);
        });
    }

    /**
     * Whether the line's billable link is already allocated to a sales invoice, per the last sync.
     */
    public function isInvoicedInXero(Organisation $organisation, ExpenseLineKey $line): bool
    {
        return LinkedTransactionLine::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->where('source_transaction_id', $line->parentTransactionId)
            ->where('source_line_item_id', $line->lineItemId)
            ->whereNotNull('target_transaction_id')
            ->exists();
    }

    public function contactExists(Organisation $organisation, string $contactId): bool
    {
        return XeroContact::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->where('xero_contact_id', $contactId)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function save(Organisation $organisation, User $user, ExpenseLineKey $line, array $values): void
    {
        LineReview::withoutGlobalScopes()->updateOrCreate(
            [
                'organisation_id' => $organisation->id,
                'source_kind' => $line->sourceKind,
                'parent_transaction_id' => $line->parentTransactionId,
                'line_item_id' => $line->lineItemId,
            ],
            [
                ...$values,
                'user_id' => $user->id,
                'reviewed_at' => now(),
            ]
        );
    }

    private function queuePush(Organisation $organisation, ExpenseLineKey $line, ?LineReviewPush $only): void
    {
        PushLineReviewToXeroJob::dispatch(
            $organisation->id,
            $line->sourceKind,
            $line->parentTransactionId,
            $line->lineItemId,
            only: $only,
        );
    }
}
