<?php

namespace App\Support;

use App\Models\ExpenseLine;
use Illuminate\Support\Str;

/**
 * Identifies one expense line within an organisation, as "source_kind|parent_transaction_id|line_item_id".
 */
final readonly class ExpenseLineKey
{
    public function __construct(
        public string $sourceKind,
        public string $parentTransactionId,
        public string $lineItemId,
    ) {}

    /**
     * Null when the value is not a well-formed key. Says nothing about whether the line exists.
     */
    public static function parse(string $key): ?self
    {
        $parts = explode('|', $key);

        if (count($parts) !== 3
            || ! in_array($parts[0], [ExpenseLine::SOURCE_SPEND, ExpenseLine::SOURCE_BILL], true)
            || ! Str::isUuid($parts[1])
            || ! Str::isUuid($parts[2])) {
            return null;
        }

        return new self(...$parts);
    }

    public static function fromRow(object $row): self
    {
        return new self((string) $row->source_kind, (string) $row->parent_transaction_id, (string) $row->line_item_id);
    }

    public function toString(): string
    {
        return $this->sourceKind.'|'.$this->parentTransactionId.'|'.$this->lineItemId;
    }
}
