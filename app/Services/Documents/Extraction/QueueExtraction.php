<?php

namespace App\Services\Documents\Extraction;

use App\Jobs\ExtractDocumentJob;
use App\Models\Document;
use Throwable;

class QueueExtraction
{
    /** Queue a document to be read, unless it is already waiting or reading is not set up. */
    public function __invoke(Document $document): bool
    {
        if (! DocumentExtractor::isConfigured()) {
            return false;
        }

        // One statement, so two clicks cannot queue (and pay for) the same document twice.
        $claimed = Document::withoutGlobalScopes()
            ->whereKey($document->id)
            ->whereNotIn('status', Document::PENDING_STATUSES)
            ->update(['status' => Document::STATUS_QUEUED, 'failure_message' => null, 'updated_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        try {
            ExtractDocumentJob::dispatch($document->organisation_id, $document->id);
        } catch (Throwable $e) {
            // Put it back, so that trying again queues it.
            Document::withoutGlobalScopes()->whereKey($document->id)->update(['status' => $document->status]);

            throw $e;
        }

        return true;
    }
}
