<?php

namespace App\Services\Documents\Publishing;

use App\Jobs\AttachDocumentJob;
use App\Models\Document;
use App\Models\DocumentEvent;
use App\Models\User;
use App\Models\XeroConnection;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Records a person's approval to attach a document to one transaction. The caller must have authorised them. */
class ApproveAttachment
{
    private const EXTENSIONS = [
        'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heif',
    ];

    /**
     * @param  int  $revision  The document revision the person was looking at
     *
     * @throws PublishException
     */
    public function __invoke(Document $document, string $xeroTransactionId, int $revision, User $user): void
    {
        $this->checkConnection($document->organisation_id);

        DB::transaction(function () use ($document, $xeroTransactionId, $revision, $user): void {
            $fresh = Document::withoutGlobalScopes()->lockForUpdate()->findOrFail($document->id);

            if ($fresh->status !== Document::STATUS_READY || $fresh->revision !== $revision) {
                throw new PublishException(__('This document changed or is not marked as ready. Check it and try again.'));
            }

            $transaction = XeroTransaction::withoutGlobalScopes()
                ->current()
                ->where('organisation_id', $fresh->organisation_id)
                ->where('xero_transaction_id', $xeroTransactionId)
                ->first();

            if ($transaction === null) {
                throw new PublishException(__('That transaction is no longer in the synced data.'));
            }

            $existing = XeroPublication::withoutGlobalScopes()
                ->where('organisation_id', $fresh->organisation_id)
                ->where('document_id', $fresh->id)
                ->first();

            if ($existing !== null && $existing->status !== XeroPublication::STATUS_FAILED) {
                throw new PublishException(__('This document is already attached, or is being attached.'));
            }

            $publication = $existing ?? new XeroPublication([
                'organisation_id' => $fresh->organisation_id,
                'document_id' => $fresh->id,
            ]);

            $publication->fill([
                'target_kind' => $transaction->source_kind,
                'xero_transaction_id' => $transaction->xero_transaction_id,
                'xero_attachment_id' => null,
                'attachment_filename' => $this->filename($fresh),
                'payload' => ['revision' => $fresh->revision, 'total' => (string) $transaction->total],
                'status' => XeroPublication::STATUS_PENDING,
                'error' => null,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ])->save();

            DocumentEvent::create([
                'organisation_id' => $fresh->organisation_id,
                'document_id' => $fresh->id,
                'user_id' => $user->id,
                'event' => DocumentEvent::ATTACH_APPROVED,
                'meta' => ['xero_transaction_id' => $transaction->xero_transaction_id],
            ]);

            AttachDocumentJob::dispatch($publication->id, $fresh->organisation_id)->afterCommit();
        });
    }

    /** @throws PublishException */
    public function checkConnection(int $organisationId): void
    {
        $connection = XeroConnection::withoutGlobalScopes()->where('organisation_id', $organisationId)->first();

        if ($connection === null || $connection->needsReauthorization() || $connection->lacksAttachmentScope()) {
            throw new PublishException(__('Reconnect Xero from the dashboard before attaching.'));
        }
    }

    /** Fixed for a document, so a repeat finds what an earlier attempt uploaded. */
    private function filename(Document $document): string
    {
        $stem = pathinfo($document->original_filename, PATHINFO_FILENAME);
        $stem = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', Str::ascii($stem)), '-');
        // A HEIC photo goes as the converted copy where there is one.
        $extension = $document->derived_path !== null
            ? pathinfo($document->derived_path, PATHINFO_EXTENSION)
            : (self::EXTENSIONS[$document->mime] ?? 'bin');

        return strtolower(substr($document->public_id, -8)).'-'.(substr($stem, 0, 60) ?: 'document').'.'.$extension;
    }
}
