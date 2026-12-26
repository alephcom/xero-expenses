<?php

namespace App\Services\ExpenseReview;

use App\Models\ExpenseLine;

/**
 * Reconciled purchases are never recoded. A line is open only when the last sync showed it is safe.
 */
final class RecodingLock
{
    /**
     * Why the account can't be chosen, or null when it can.
     *
     * @param  mixed  $isReconciled  as stored for spend money
     * @param  mixed  $hasPayments  as stored for bills
     */
    public static function reason(string $sourceKind, mixed $isReconciled, ?string $status, mixed $hasPayments): ?string
    {
        if ($sourceKind === ExpenseLine::SOURCE_SPEND) {
            return match (true) {
                $isReconciled === null => __('Sync from Xero to check whether this is reconciled.'),
                (bool) $isReconciled => __('This is reconciled in Xero, so its account is left as it is.'),
                default => null,
            };
        }

        // Xero doesn't say whether a bill's payments are reconciled, so any payment locks it.
        return match (true) {
            $status === 'PAID' || ($hasPayments !== null && (bool) $hasPayments) => __('This bill has a payment, which may be reconciled, so its account is left as it is.'),
            $hasPayments === null => __('Sync from Xero to check whether this bill has payments.'),
            default => null,
        };
    }
}
