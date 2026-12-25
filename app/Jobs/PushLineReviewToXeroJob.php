<?php

namespace App\Jobs;

use App\Enums\LineReviewPush;
use App\Exceptions\XeroReauthorizationRequiredException;
use App\Jobs\Middleware\EnsureMinimumDuration;
use App\Jobs\Middleware\XeroOrganisationLock;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\XeroConnection;
use App\Services\Xero\XeroLineReviewWritebackService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PushLineReviewToXeroJob implements ShouldQueue
{
    use Queueable;

    /** Keep below the queue connection's retry_after so a running push is never picked up twice. */
    public int $timeout = 120;

    /** Bounds re-dispatches after a reconnect race so a persistently failing refresh cannot loop. */
    private const MAX_REAUTH_RETRIES = 3;

    public const GAVE_UP_MESSAGE = 'This change could not be sent to Xero in time. Save it again to retry.';

    /**
     * A real property default (not a promoted constructor parameter) so jobs queued before this property
     * existed, which unserialize without running the constructor, still read 0.
     */
    public int $reauthRetries = 0;

    /** The only part to send, or null for all of it. Not promoted, for the same reason as above. */
    public ?LineReviewPush $only = null;

    /** Releases while another Xero job holds the organisation lock are fine; a real error is not retried. */
    public int $maxExceptions = 1;

    public function __construct(
        public int $organisationId,
        public string $sourceKind,
        public string $parentTransactionId,
        public string $lineItemId,
        int $reauthRetries = 0,
        ?LineReviewPush $only = null,
    ) {
        $this->only = $only;
        $this->reauthRetries = $reauthRetries;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        // One Xero job per organisation at a time, shared with SyncXeroOrganisationJob: concurrent pushes
        // for the same line could create duplicate billable links, and both a push and a sync rewrite
        // the organisation's local link mirror.
        return [
            XeroOrganisationLock::for($this->organisationId, $this->timeout),
            new EnsureMinimumDuration,
        ];
    }

    /**
     * Overlap releases count as attempts, so bound retries by time rather than a fixed count.
     */
    public function retryUntil(): \DateTimeInterface
    {
        // A staggered retry (see XeroOAuthController) waits its delay before the first attempt, so the
        // retry window must start after that delay.
        $delay = is_int($this->delay) ? $this->delay : 0;

        return now()->addMinutes(30)->addSeconds($delay);
    }

    public function handle(XeroLineReviewWritebackService $writeback): void
    {
        $organisation = Organisation::query()->find($this->organisationId);
        if ($organisation === null) {
            return;
        }

        $review = $this->review();

        if ($review === null) {
            return;
        }

        try {
            $writeback->push($organisation, $review, $this->only);
            $this->clearError($review);
        } catch (XeroReauthorizationRequiredException $e) {
            // An admin may have reconnected while this push was in flight with the old token. The
            // reconnect retry already ran, so try again with the restored tokens instead of recording a stale error.
            if ($this->retryIfReconnected()) {
                return;
            }

            // Expected until an admin reconnects Xero: no stack trace, and the review shows the reason.
            Log::warning('Xero line review write-back skipped: reauthorization required', [
                'organisation_id' => $this->organisationId,
            ]);
            $this->recordError($review, $e->getMessage());

            // A reconnect between the check above and the error being recorded didn't find it to retry.
            $this->retryIfReconnected();
        } catch (\Throwable $e) {
            Log::warning('Xero line review write-back failed', [
                'organisation_id' => $this->organisationId,
                'source_kind' => $this->sourceKind,
                'parent_transaction_id' => $this->parentTransactionId,
                'line_item_id' => $this->lineItemId,
                'exception' => $e,
            ]);
            if ($this->only !== LineReviewPush::Note) {
                $review->finishInvoicingPush();
            }
            $this->recordError($review, Str::limit($e->getMessage(), 2000));
        }
    }

    /**
     * The queue gave up on this job, for example because it waited too long. Show that on the line, as
     * nothing else will send the change, unless a later push already has.
     */
    public function failed(?\Throwable $e): void
    {
        $review = $this->review();
        if ($review === null) {
            return;
        }

        $writeback = app(XeroLineReviewWritebackService::class);
        $unsent = array_filter(LineReviewPush::parts($this->only), fn (LineReviewPush $part): bool => match ($part) {
            LineReviewPush::Invoicing => $review->invoicing_push_pending_at !== null,
            LineReviewPush::Note => $writeback->hasUnsentNote($review),
        });
        $this->setErrors($review, array_values($unsent), self::GAVE_UP_MESSAGE);
    }

    private function review(): ?LineReview
    {
        return LineReview::withoutGlobalScopes()
            ->where('organisation_id', $this->organisationId)
            ->where('source_kind', $this->sourceKind)
            ->where('parent_transaction_id', $this->parentTransactionId)
            ->where('line_item_id', $this->lineItemId)
            ->first();
    }

    private function retryIfReconnected(): bool
    {
        $restored = XeroConnection::withoutGlobalScopes()
            ->where('organisation_id', $this->organisationId)
            ->whereNull('reauthorization_required_at')
            ->exists();
        if (! $restored || $this->reauthRetries >= self::MAX_REAUTH_RETRIES) {
            return false;
        }

        // A fresh job rather than release(): retryUntil is fixed at dispatch, and this job may have
        // spent most of its window waiting on the organisation lock.
        self::dispatch(
            $this->organisationId,
            $this->sourceKind,
            $this->parentTransactionId,
            $this->lineItemId,
            $this->reauthRetries + 1,
            $this->only,
        )->delay(10);

        return true;
    }

    private function clearError(LineReview $review): void
    {
        $this->setErrors($review, LineReviewPush::parts($this->only), null);
    }

    private function recordError(LineReview $review, string $message): void
    {
        $this->setErrors($review, LineReviewPush::parts($this->only), $message);
    }

    /**
     * Sending one part says nothing about the other, so its error stays.
     *
     * @param  list<LineReviewPush>  $parts
     */
    private function setErrors(LineReview $review, array $parts, ?string $message): void
    {
        $review->refresh();
        foreach ($parts as $part) {
            $review->forceFill([$part->errorColumn() => $message]);
        }
        $review->saveQuietly();
    }
}
