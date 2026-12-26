<?php

namespace App\Jobs;

use App\Models\Document;
use App\Models\DocumentExtraction;
use App\Models\Organisation;
use App\Services\Documents\DocumentFields;
use App\Services\Documents\Extraction\DocumentExtractor;
use App\Services\Documents\Extraction\ExtractionException;
use App\Services\Documents\Extraction\ExtractionResult;
use App\Services\Documents\Extraction\FilePreparer;
use App\Services\Documents\Extraction\NumberChecks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ExtractDocumentJob implements ShouldQueue
{
    use Queueable;

    /** Above the API client's timeout with its one retry, and below the queue's retry_after. */
    public int $timeout = 300;

    public int $tries = 4;

    public function __construct(public int $organisationId, public int $documentId)
    {
        $this->onQueue((string) config('services.anthropic.queue'));
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->documentId))->releaseAfter(60)->expireAfter($this->timeout + 60)];
    }

    public function handle(DocumentExtractor $extractor, FilePreparer $preparer, NumberChecks $checks, DocumentFields $fields): void
    {
        $document = $this->document();

        // Deleted, already read, or marked failed while waiting: the Retry button queues a fresh job.
        if ($document === null || ! in_array($document->status, Document::PENDING_STATUSES, true)) {
            return;
        }

        if (Organisation::query()->find($this->organisationId)?->isSuspended()) {
            $document->update(['status' => Document::STATUS_FAILED, 'failure_message' => __('This organisation is suspended, so the document was not read.')]);

            return;
        }

        $document->update(['status' => Document::STATUS_EXTRACTING]);

        try {
            $disk = Storage::disk(Document::DISK);

            if (! $disk->exists($document->storage_path)) {
                throw new ExtractionException(__('The stored file is missing. Upload it again.'));
            }

            $file = $preparer->prepare((string) $disk->get($document->storage_path), $document->mime);

            if ($file->converted) {
                $derived = dirname($document->storage_path).'/derived.jpg';
                $disk->put($derived, $file->contents);
                $document->update(['derived_path' => $derived]);
            }

            $result = $extractor->extract($file);
        } catch (ExtractionException $e) {
            $this->record($document, $e->result, [], $e->getMessage());

            if ($e->retryable && $this->attempts() < $this->tries) {
                $document->update(['status' => Document::STATUS_QUEUED]);
                $this->release($this->backoff()[$this->attempts() - 1] ?? 600);

                return;
            }

            $document->update(['status' => Document::STATUS_FAILED, 'failure_message' => $e->getMessage()]);

            return;
        }

        // All or nothing, so a reading is never recorded without reaching the fields people see.
        DB::transaction(function () use ($document, $result, $checks, $fields): void {
            $this->record($document, $result, $checks->run($result->data), null);
            $fields->applyReading($document, $result->data);
            $document->update(['status' => Document::STATUS_NEEDS_REVIEW, 'failure_message' => null]);
        });
    }

    public function failed(?Throwable $exception): void
    {
        $document = $this->document();

        if ($document !== null && in_array($document->status, Document::PENDING_STATUSES, true)) {
            $document->update(['status' => Document::STATUS_FAILED, 'failure_message' => __('Reading failed. Please try again.')]);
        }
    }

    private function document(): ?Document
    {
        return Document::withoutGlobalScopes()
            ->where('organisation_id', $this->organisationId)
            ->find($this->documentId);
    }

    /**
     * @param  list<string>  $warnings
     */
    private function record(Document $document, ?ExtractionResult $result, array $warnings, ?string $error): void
    {
        DocumentExtraction::create([
            'organisation_id' => $document->organisation_id,
            'document_id' => $document->id,
            'model' => $result?->model ?? (string) config('services.anthropic.model'),
            'stop_reason' => $result?->stopReason,
            'data' => $result?->data,
            'warnings' => $warnings,
            'input_tokens' => $result?->inputTokens ?? 0,
            'output_tokens' => $result?->outputTokens ?? 0,
            'error' => $error,
        ]);
    }
}
