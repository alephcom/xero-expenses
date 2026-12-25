<?php

namespace App\Services\ExpenseReview;

use App\Jobs\PushLineReviewToXeroJob;
use App\Models\ExpenseLine;
use App\Models\LineReview;
use App\Models\LinkedTransactionLine;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroContact;
use App\Support\ExpenseLineKey;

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
        foreach ($lines as $line) {
            $this->save($organisation, $user, $line, ['is_reviewed' => $value]);
        }
    }

    /**
     * Change the invoice flag, the customer to invoice, or both, and queue one push to Xero per line.
     * Lines already on a sales invoice in Xero are skipped.
     *
     * @param  list<ExpenseLineKey>  $lines
     * @param  array{needs_invoicing?: bool, selected_contact_id?: ?string}  $changes  contact ids must pass {@see self::contactExists()} first
     * @return array{updated: list<ExpenseLineKey>, skipped: list<ExpenseLineKey>}
     */
    public function updateInvoicing(Organisation $organisation, User $user, array $lines, array $changes): array
    {
        $updated = [];
        $skipped = [];

        // Ticking starts a new link request; forget any link recorded from Xero so a sync
        // that runs before the push doesn't treat the missing link as removed in Xero.
        if ($changes['needs_invoicing'] ?? false) {
            $changes['xero_billable_link_id'] = null;
        }

        foreach ($lines as $line) {
            if ($this->isInvoicedInXero($organisation, $line)) {
                $skipped[] = $line;

                continue;
            }

            $this->save($organisation, $user, $line, $changes);
            $this->queuePush($organisation, $line);
            $updated[] = $line;
        }

        return ['updated' => $updated, 'skipped' => $skipped];
    }

    /**
     * Notes are appended to the parent transaction's history in Xero, where they cannot be removed.
     */
    public function setNotes(Organisation $organisation, User $user, ExpenseLineKey $line, string $notes): void
    {
        $this->save($organisation, $user, $line, ['notes' => $notes !== '' ? $notes : null]);
        $this->queuePush($organisation, $line);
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

    private function queuePush(Organisation $organisation, ExpenseLineKey $line): void
    {
        PushLineReviewToXeroJob::dispatch(
            $organisation->id,
            $line->sourceKind,
            $line->parentTransactionId,
            $line->lineItemId,
        );
    }
}
