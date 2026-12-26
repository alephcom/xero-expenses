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

        $committed = false;

        try {
            // Together, so a worker stopping in between cannot leave a document queued with no job.
            // The database queue saves the job in the same transaction; other queues send it after.
            $claimed = DB::transaction(function () use ($document, &$committed): bool {
                // One statement, so two clicks cannot queue (and pay for) the same document twice.
                $claimed = Document::withoutGlobalScopes()
                    ->whereKey($document->id)
                    ->whereNotIn('status', Document::PENDING_STATUSES)
                    ->update(['status' => Document::STATUS_QUEUED, 'failure_message' => null, 'updated_at' => now()]);

                if ($claimed === 0) {
                    return false;
                }

                // Registered first, so it runs before a job that is sent after the commit.
                DB::afterCommit(function () use (&$committed): void {
                    $committed = true;
                });

                ExtractDocumentJob::dispatch($document->organisation_id, $document->id);

                return true;
            });
        } catch (Throwable $e) {
            // A rollback has already undone the claim, and someone else may have claimed the document
            // since. Only a claim that was saved, then not sent, is put back.
            if ($committed) {
                Document::withoutGlobalScopes()->whereKey($document->id)->update(['status' => $document->status]);
            }

            throw $e;
        }

        if (! $claimed) {
            return false;
        }

        return true;
    }
}
