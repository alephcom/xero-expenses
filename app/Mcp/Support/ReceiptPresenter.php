<?php

namespace App\Mcp\Support;

use App\Models\Document;
use App\Models\Organisation;
use App\Models\XeroPublication;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\DocumentWarnings;
use Illuminate\Validation\ValidationException;

/** Finds receipts for an assistant, and shapes them for it. */
class ReceiptPresenter
{
    public function __construct(
        private readonly DocumentFields $fields,
        private readonly DocumentWarnings $warnings,
    ) {}

    /** @return array<string, mixed> */
    public function present(Organisation $organisation, Document $document): array
    {
        return [
            'receipt_id' => $document->public_id,
            'file' => $document->original_filename,
            'added_at' => $document->created_at?->toIso8601String(),
            'added_by' => $document->source,
            'status' => $document->statusLabel(),
            'problem' => $document->failure_message,
            // Empty where nothing was read.
            'values' => $this->fields->formFrom($document),
            'warnings' => in_array($document->status, Document::PENDING_STATUSES, true) ? [] : $this->warnings($document),
            'review_url' => route('orgs.documents', ['organisation' => $organisation, 'open' => $document->public_id]),
        ];
    }

    /** @return list<string> */
    public function warnings(Document $document): array
    {
        return $this->warnings->for($document, $this->fields->formFrom($document), $this->fields->linesFrom($document));
    }

    /**
     * A receipt that can still be changed or attached.
     *
     * @throws ValidationException
     */
    public function findOpen(Organisation $organisation, string $receiptId): Document
    {
        $document = Document::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->where('public_id', $receiptId)
            ->first();

        $problem = match (true) {
            $document === null => 'That receipt does not exist in this organisation. Use list_unmatched_receipts to get valid ids.',
            in_array($document->status, Document::PENDING_STATUSES, true) => 'That receipt is still being read. Try again in a few minutes.',
            XeroPublication::withoutGlobalScopes()
                ->where('organisation_id', $organisation->id)
                ->where('document_id', $document->id)
                ->where('status', '!=', XeroPublication::STATUS_FAILED)
                ->exists() => 'That receipt is already attached, or is being attached.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['receipt_id' => $problem]);
        }

        return $document;
    }
}
