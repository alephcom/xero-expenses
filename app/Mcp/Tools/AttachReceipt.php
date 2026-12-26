<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\ReceiptPresenter;
use App\Models\Document;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroContact;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use App\Services\Documents\DocumentEditor;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\Publishing\ApproveAttachment;
use App\Services\Documents\Publishing\PublishException;
use App\Services\Documents\StaleDocumentException;
use App\Services\Xero\XeroWebTransactionUrl;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('attach_receipt')]
#[Description('Attach a receipt in this app to a purchase in Xero. This app cannot remove the file from Xero afterwards. Needs two calls: a preview, then a confirmation. Tell the user about every warning in the preview, and anything that differs between the receipt and the purchase; confirming accepts them and marks the receipt as checked by the user.')]
#[IsDestructive]
#[IsOpenWorld]
class AttachReceipt extends XeroWriteTool
{
    public function __construct(
        private readonly ReceiptPresenter $receipts,
        private readonly DocumentEditor $editor,
        private readonly DocumentFields $fields,
        private readonly ApproveAttachment $approve,
        private readonly XeroWebTransactionUrl $urls,
    ) {}

    protected function ability(): string
    {
        return 'manageDocuments';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'organisation' => $this->organisationSchema($schema),
            'receipt_id' => $schema->string()->description('receipt_id from list_unmatched_receipts.')->required(),
            'transaction_id' => $schema->string()
                ->description('transaction_id of the purchase, from list_unmatched_receipts (looks_like) or find_missing_receipts.')->required(),
            'confirmation_token' => $this->confirmationSchema($schema),
        ];
    }

    protected function run(Request $request, Organisation $organisation, User $user): Response|ResponseFactory
    {
        $input = $request->validate([
            'receipt_id' => ['required', 'string'],
            'transaction_id' => ['required', 'string'],
        ]);

        XeroPublication::failStale($organisation->id);

        return $this->previewThenApply(
            $request,
            $organisation,
            $user,
            ['organisation' => $organisation->id, ...$input],
            fn (): array => $this->preview($organisation, $input['receipt_id'], $input['transaction_id']),
            fn (): ResponseFactory => $this->attach($organisation, $user, $input['receipt_id'], $input['transaction_id']),
        );
    }

    /**
     * Refuses here whatever would stop the attachment, so the user is never asked to confirm one that can't work.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function preview(Organisation $organisation, string $receiptId, string $transactionId): array
    {
        $document = $this->receipts->findOpen($organisation, $receiptId);
        $receipt = $this->receipts->present($organisation, $document);

        if (in_array($document->kind, ['credit_note', 'statement'], true)) {
            $this->refuse('Credit notes and statements are handled in Xero by hand.');
        }

        $missing = array_filter(
            ['supplier_name', 'document_date', 'currency', 'total'],
            fn (string $key): bool => $receipt['values'][$key] === '',
        );
        if ($missing !== []) {
            $this->refuse('These values are missing from the receipt: '.implode(', ', $missing).'. Ask the user for them, then use update_receipt.');
        }

        try {
            $this->approve->checkConnection($organisation->id);
        } catch (PublishException $e) {
            $this->refuse($e->getMessage());
        }

        $transaction = XeroTransaction::withoutGlobalScopes()
            ->current()
            ->where('organisation_id', $organisation->id)
            ->where('xero_transaction_id', $transactionId)
            ->first();
        if ($transaction === null) {
            throw ValidationException::withMessages(['transaction_id' => 'That purchase is not in the synced data. Use find_missing_receipts or list_unmatched_receipts to get valid ids.']);
        }

        return [
            'receipt' => $receipt,
            // Changes with every edit, including to the receipt's lines, so the preview is only good for this one.
            'receipt_revision' => $document->revision,
            'purchase' => [
                'transaction_id' => $transaction->xero_transaction_id,
                'type' => $transaction->source_kind,
                'date' => $transaction->occurred_on?->toDateString(),
                'supplier' => XeroContact::withoutGlobalScopes()
                    ->where('organisation_id', $organisation->id)
                    ->where('xero_contact_id', $transaction->xero_contact_id)
                    ->value('name'),
                'reference' => $transaction->reference,
                'total' => number_format((float) $transaction->total, 2, '.', ''),
                'currency' => $transaction->currency_code,
                'xero_url' => $this->urls->forLine($organisation->xero_short_code, (string) $transaction->source_kind, (string) $transaction->xero_transaction_id),
            ],
            'purchase_already_has_a_file' => $transaction->has_attachments || XeroPublication::withoutGlobalScopes()
                ->where('organisation_id', $organisation->id)
                ->where('xero_transaction_id', $transaction->xero_transaction_id)
                ->where('status', '!=', XeroPublication::STATUS_FAILED)
                ->exists(),
            'effect' => 'The file is added to the purchase in Xero, and this app cannot remove it. The receipt is marked as checked by the user.',
        ];
    }

    /** @throws ValidationException Which also undoes marking the receipt as checked */
    private function attach(Organisation $organisation, User $user, string $receiptId, string $transactionId): ResponseFactory
    {
        $document = $this->receipts->findOpen($organisation, $receiptId);

        try {
            if ($document->status !== Document::STATUS_READY) {
                $this->editor->save(
                    $document,
                    $this->fields->formFrom($document),
                    $this->fields->linesFrom($document),
                    $document->revision,
                    $user,
                    $this->receipts->warnings($document),
                );
            }

            ($this->approve)($document, $transactionId, $document->revision, $user);
        } catch (PublishException $e) {
            $this->refuse($e->getMessage());
        } catch (StaleDocumentException) {
            $this->refuse('Someone else changed this receipt at the same time. Call again without a token for a new preview.');
        }

        $this->audit($organisation, $user, __('Receipt attached to a purchase'), [
            'receipt_id' => $document->public_id,
            'transaction_id' => $transactionId,
        ]);

        return Response::structured([
            'status' => 'queued_for_xero',
            'message' => 'Queued to be attached in Xero. If it fails, the receipt shows up again in list_unmatched_receipts with the reason.',
        ]);
    }

    /** @throws ValidationException */
    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['receipt_id' => 'Nothing was attached. '.$message]);
    }
}
