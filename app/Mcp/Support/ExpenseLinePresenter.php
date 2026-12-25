<?php

namespace App\Mcp\Support;

use App\Models\LineReview;
use App\Models\Organisation;
use App\Services\Xero\XeroWebTransactionUrl;
use App\Support\ExpenseLineKey;

/**
 * Shapes a row from ExpenseLineReviewListQuery for an assistant.
 */
class ExpenseLinePresenter
{
    public function __construct(private readonly XeroWebTransactionUrl $urls) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Organisation $organisation, object $row): array
    {
        return [
            'line_id' => ExpenseLineKey::fromRow($row)->toString(),
            'date' => substr((string) $row->occurred_on, 0, 10),
            'type' => (string) $row->source_kind,
            'supplier' => $row->parent_contact_name,
            'description' => $row->description,
            'reference' => $row->parent_reference,
            'account' => trim($row->account_code.' '.$row->account_name),
            'amount' => number_format((float) $row->line_amount, 2, '.', ''),
            'currency' => $row->currency_code,
            'reviewed' => (bool) $row->is_reviewed,
            'needs_invoicing' => (bool) $row->needs_invoicing,
            'invoice_to' => $row->selected_contact_id === null ? null : [
                'contact_id' => $row->selected_contact_id,
                'name' => $row->selected_contact_name,
            ],
            'linked_customer_in_xero' => $row->linked_contact_name,
            'invoiced_in_xero' => $row->billable_link_target_transaction_id !== null,
            'notes' => $row->notes,
            'xero_push_error' => LineReview::describePushErrors($row->xero_push_error, $row->xero_note_push_error),
            'xero_url' => $this->urls->forLine($organisation->xero_short_code, (string) $row->source_kind, (string) $row->parent_transaction_id),
        ];
    }
}
