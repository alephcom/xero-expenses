<?php

namespace App\Services\Documents\Matching;

use App\Models\XeroPublication;
use Illuminate\Support\Collection;

final class ReceiptSummary
{
    /**
     * @param  Collection<int, XeroPublication>  $publications
     * @param  array<int, MatchCandidate>  $best  Keyed by the id of a document that is not attached
     */
    public function __construct(
        public readonly Collection $publications,
        public readonly array $best,
    ) {}

    /** @return list<string> */
    public function transactionsWith(string ...$statuses): array
    {
        return $this->publications->whereIn('status', $statuses)->pluck('xero_transaction_id')->unique()->values()->all();
    }

    /** @return list<string> */
    public function matchedTransactions(): array
    {
        return array_values(array_unique(array_map(fn (MatchCandidate $c): string => $c->transaction->xero_transaction_id, $this->best)));
    }

    /**
     * Purchases with no receipt anywhere (leaving aside those marked as needing none): none sent from here, none in Xero, and none waiting that looks right.
     *
     * @return list<string> The transactions to leave out, besides those Xero has a file for
     */
    public function notMissing(): array
    {
        return [
            ...$this->transactionsWith(XeroPublication::STATUS_DONE, XeroPublication::STATUS_PENDING, XeroPublication::STATUS_FAILED),
            ...$this->matchedTransactions(),
        ];
    }

    /**
     * Documents that look like they belong to the transaction, strongest first.
     *
     * @return list<int>
     */
    public function documentsMatching(string $transactionId): array
    {
        return collect($this->best)
            ->filter(fn (MatchCandidate $c): bool => $c->transaction->xero_transaction_id === $transactionId)
            ->sortByDesc(fn (MatchCandidate $c): int => $c->score)
            ->keys()
            ->all();
    }

    /** attached, attaching, failed, match, xero, not_needed or missing */
    public function statusFor(string $transactionId, bool $hasFileInXero, bool $notNeeded = false): string
    {
        $statuses = $this->publications->where('xero_transaction_id', $transactionId)->pluck('status');

        return match (true) {
            $statuses->contains(XeroPublication::STATUS_DONE) => 'attached',
            $statuses->contains(XeroPublication::STATUS_PENDING) => 'attaching',
            $statuses->contains(XeroPublication::STATUS_FAILED) => 'failed',
            $this->documentsMatching($transactionId) !== [] => 'match',
            $hasFileInXero => 'xero',
            $notNeeded => 'not_needed',
            default => 'missing',
        };
    }
}
