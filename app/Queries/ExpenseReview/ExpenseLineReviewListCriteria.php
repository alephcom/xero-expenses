<?php

namespace App\Queries\ExpenseReview;

readonly class ExpenseLineReviewListCriteria
{
    public function __construct(
        public int $organisationId,
        public string $dateFrom,
        public string $dateTo,
        public string $hasLink,
        public string $needsInvoicing,
        public string $reviewed,
        public string $search,
        public string $sortColumn,
        public string $sortDirection,
        /** @var list<string>|null Only these transactions, when not null */
        public ?array $onlyTransactions = null,
        /** @var list<string> */
        public array $exceptTransactions = [],
        /** Also require that Xero has a file on the transaction (true) or has none (false). */
        public ?bool $hasFileInXero = null,
        /** @var list<string> Transactions that pass the file test whatever Xero says */
        public array $alsoTransactions = [],
        /** Only purchases marked as needing no receipt (true) or only the others (false). */
        public ?bool $receiptNotNeeded = null,
    ) {}
}
