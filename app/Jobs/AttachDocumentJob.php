<?php

namespace App\Jobs;

use App\Exceptions\XeroReauthorizationRequiredException;
use App\Jobs\Middleware\XeroOrganisationLock;
use App\Models\DocumentEvent;
use App\Models\Organisation;
use App\Models\XeroPublication;
use App\Models\XeroTransaction;
use App\Services\Documents\Publishing\PublishException;
use App\Services\Documents\Publishing\XeroAttacher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

class AttachDocumentJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    /** Releases while another Xero job holds the lock are fine; a real error is not retried. */
    public int $maxExceptions = 1;

    public function __construct(
        public int $publicationId,
        public int $organisationId,
    ) {}

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [XeroOrganisationLock::for($this->organisationId, $this->timeout)];
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(XeroAttacher $attacher): void
    {
        $publication = $this->pending();
        $organisation = Organisation::query()->find($this->organisationId);

        if ($publication === null || $organisation === null) {
            return;
        }

        if ($organisation->isSuspended()) {
            $this->recordFailure($publication, __('This organisation is suspended, so nothing was sent to Xero.'));

            return;
        }

        try {
            $attachmentId = $attacher->attach($organisation, $publication);
        } catch (PublishException|XeroReauthorizationRequiredException $e) {
            $this->recordFailure($publication, $e->getMessage());

            return;
        } catch (RequestException $e) {
            $status = $e->response->status();
            Log::warning('Xero attachment failed', ['publication_id' => $publication->id, 'status' => $status]);
            $this->recordFailure($publication, in_array($status, [401, 403], true)
                ? __('Xero refused access. Reconnect Xero from the dashboard, then try again.')
                : __('Xero refused the request (HTTP :status). Try again later.', ['status' => $status]));

            return;
        } catch (ConnectionException) {
            $this->recordFailure($publication, __('Xero could not be reached. Attach to the same transaction again; it will not be added twice.'));

            return;
        }

        $publication->update([
            'status' => XeroPublication::STATUS_DONE,
            'xero_attachment_id' => $attachmentId,
            'error' => null,
        ]);
        XeroTransaction::withoutGlobalScopes()
            ->where('organisation_id', $this->organisationId)
            ->where('xero_transaction_id', $publication->xero_transaction_id)
            ->update(['has_attachments' => true]);
        $this->record($publication, DocumentEvent::ATTACHED);
    }

    public function failed(?\Throwable $e): void
    {
        $publication = $this->pending();

        if ($publication !== null) {
            $this->recordFailure($publication, __(XeroPublication::GAVE_UP_MESSAGE));
        }
    }

    private function pending(): ?XeroPublication
    {
        return XeroPublication::withoutGlobalScopes()
            ->where('organisation_id', $this->organisationId)
            ->where('status', XeroPublication::STATUS_PENDING)
            ->find($this->publicationId);
    }

    private function recordFailure(XeroPublication $publication, string $message): void
    {
        $publication->update(['status' => XeroPublication::STATUS_FAILED, 'error' => $message]);
        $this->record($publication, DocumentEvent::ATTACH_FAILED);
    }

    private function record(XeroPublication $publication, string $event): void
    {
        DocumentEvent::create([
            'organisation_id' => $this->organisationId,
            'document_id' => $publication->document_id,
            'user_id' => $publication->approved_by,
            'event' => $event,
            'meta' => ['xero_transaction_id' => $publication->xero_transaction_id],
        ]);
    }
}
