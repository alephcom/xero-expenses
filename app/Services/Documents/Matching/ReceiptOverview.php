<?php

namespace App\Services\Documents\Matching;

use App\Models\Document;
use App\Models\XeroPublication;

/** Which receipts are not yet on a purchase, and which purchases they look like. It never writes. */
class ReceiptOverview
{
    /** Older unattached documents are listed but not matched, to bound the work per page. */
    private const MATCH_LIMIT = 200;

    public function __construct(private readonly TransactionMatcher $matcher) {}

    public function for(int $organisationId): ReceiptSummary
    {
        XeroPublication::failStale($organisationId);

        $publications = XeroPublication::withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->get(['document_id', 'xero_transaction_id', 'status']);

        $taken = $publications->where('status', '!=', XeroPublication::STATUS_FAILED);

        $open = Document::withoutGlobalScopes()
            ->where('organisation_id', $organisationId)
            ->whereNotIn('id', $taken->pluck('document_id'))
            ->whereNotIn('status', Document::PENDING_STATUSES)
            ->whereNotNull('document_date')
            ->whereNotNull('total')
            ->latest('id')
            ->limit(self::MATCH_LIMIT)
            ->get();

        $takenIds = $taken->pluck('xero_transaction_id')->flip();
        $best = [];

        foreach ($this->matcher->matchAll($organisationId, $open) as $documentId => $result) {
            $candidate = collect([$result->suggested])->filter()->concat($result->likely)
                ->first(fn (MatchCandidate $c): bool => ! $takenIds->has($c->transaction->xero_transaction_id));

            if ($candidate !== null) {
                $best[$documentId] = $candidate;
            }
        }

        return new ReceiptSummary($publications, $best);
    }
}
