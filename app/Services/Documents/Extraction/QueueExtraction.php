<?php

namespace App\Services\Documents\Extraction;

use App\Jobs\ExtractDocumentJob;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Throwable;

class QueueExtraction
{
    /** Queue a document to be read, unless it is already waiting or reading is not set up. */
    public function __invoke(Document $document): bool
    {
        if (! DocumentExtractor::isConfigured()) {
            return false;
        }

        try {
            // Together, so a worker stopping in between cannot leave a document queued with no job.
            // The database queue saves the job in the same transaction; other queues send it after.
            $claimed = DB::transaction(function () use ($document): bool {
                // One statement, so two clicks cannot queue (and pay for) the same document twice.
                $claimed = Document::withoutGlobalScopes()
                    ->whereKey($document->id)
                    ->whereNotIn('status', Document::PENDING_STATUSES)
                    ->update(['status' => Document::STATUS_QUEUED, 'failure_message' => null, 'updated_at' => now()]);

                if ($claimed === 0) {
                    return false;
                }

                ExtractDocumentJob::dispatch($document->organisation_id, $document->id);

                return true;
            });
        } catch (Throwable $e) {
            // Put it back, so that trying again queues it.
            Document::withoutGlobalScopes()->whereKey($document->id)->update(['status' => $document->status]);

            throw $e;
        }

        if (! $claimed) {
            return false;
        }

        return true;
    }
}
