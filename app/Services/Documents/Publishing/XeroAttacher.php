<?php

namespace App\Services\Documents\Publishing;

use App\Models\Document;
use App\Models\ExpenseLine;
use App\Models\Organisation;
use App\Models\XeroPublication;
use App\Services\Documents\Extraction\ExtractionException;
use App\Services\Documents\Extraction\FilePreparer;
use App\Services\Documents\Extraction\NumberChecks;
use App\Services\Xero\XeroApiClient;
use Illuminate\Support\Facades\Storage;

/** Uploads an approved document to its transaction. Safe to run again for the same publication. */
class XeroAttacher
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    private const MAX_ATTACHMENTS = 10;

    public function __construct(
        private readonly XeroApiClient $client,
        private readonly FilePreparer $preparer,
    ) {}

    /**
     * @return string The attachment's ID in Xero
     *
     * @throws PublishException
     */
    public function attach(Organisation $organisation, XeroPublication $publication): string
    {
        $document = Document::withoutGlobalScopes()
            ->where('organisation_id', $organisation->id)
            ->find($publication->document_id);

        if ($document === null || $document->status !== Document::STATUS_READY
            || $document->revision !== ($publication->payload['revision'] ?? null)) {
            throw new PublishException(__('The document changed after you approved it, so nothing was sent. Check it and attach again.'));
        }

        if ($organisation->xeroConnection?->lacksAttachmentScope()) {
            throw new PublishException(__('Reconnect Xero from the dashboard before attaching.'));
        }

        $endpoint = $publication->target_kind === ExpenseLine::SOURCE_BILL ? 'Invoices' : 'BankTransactions';
        $path = $endpoint.'/'.$publication->xero_transaction_id;

        // Ask Xero again: the synced copy may be out of date.
        $current = $this->client->get($organisation, $path)[$endpoint][0] ?? null;

        if ($current === null || in_array($current['Status'] ?? '', ['DELETED', 'VOIDED'], true)) {
            throw new PublishException(__('That transaction has been deleted or voided in Xero. Sync, then choose again.'));
        }

        if (NumberChecks::cents((string) ($current['Total'] ?? '')) !== NumberChecks::cents((string) ($publication->payload['total'] ?? ''))) {
            throw new PublishException(__('The amount of that transaction changed in Xero. Sync, then choose again.'));
        }

        $attachments = $this->client->get($organisation, $path.'/Attachments')['Attachments'] ?? [];

        foreach ($attachments as $attachment) {
            if (strcasecmp((string) ($attachment['FileName'] ?? ''), $publication->attachment_filename) === 0) {
                return (string) ($attachment['AttachmentID'] ?? '');
            }
        }

        if (count($attachments) >= self::MAX_ATTACHMENTS) {
            throw new PublishException(__('That transaction already has 10 attachments, the most Xero allows.'));
        }

        [$contents, $mime] = $this->file($document);

        $response = $this->client->putFile(
            $organisation,
            $path.'/Attachments/'.rawurlencode($publication->attachment_filename),
            $contents,
            $mime,
        );

        return (string) ($response['Attachments'][0]['AttachmentID'] ?? '');
    }

    /** @return array{string, string} */
    private function file(Document $document): array
    {
        $stored = $document->derived_path ?? $document->storage_path;
        $contents = Storage::disk(Document::DISK)->get($stored);

        if ($contents === null) {
            throw new PublishException(__('The stored file is missing. Upload it again.'));
        }

        $mime = $document->derived_path !== null ? 'image/jpeg' : $document->mime;

        if (strlen($contents) > self::MAX_BYTES && str_starts_with($mime, 'image/')) {
            try {
                $prepared = $this->preparer->prepare($contents, $mime);
                [$contents, $mime] = [$prepared->contents, $prepared->mime];
            } catch (ExtractionException $e) {
                throw new PublishException($e->getMessage());
            }
        }

        if (strlen($contents) > self::MAX_BYTES) {
            throw new PublishException(__('The file is over Xero’s 10 MB limit. Attach it in Xero, or upload a smaller copy.'));
        }

        return [$contents, $mime];
    }
}
