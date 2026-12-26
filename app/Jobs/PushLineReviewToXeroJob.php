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
use Illuminate\Support\Facades\DB;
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

    public const SUSPENDED_MESSAGE = 'This organisation is suspended, so the change was not sent to Xero.';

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

        if ($organisation->isSuspended()) {
            foreach (LineReviewPush::parts($this->only) as $part) {
                if (($review = $this->review()) === null) {
                    return;
                }
                if ($part === LineReviewPush::Invoicing) {
                    $review->finishInvoicingPush();
                }
                $this->setError($review, $part, __(self::SUSPENDED_MESSAGE));
            }

            return;
        }

        // Separately, so that one part failing says nothing about the other.
        foreach (LineReviewPush::parts($this->only) as $part) {
            $this->push($writeback, $organisation, $part);
        }
    }

    private function push(XeroLineReviewWritebackService $writeback, Organisation $organisation, LineReviewPush $part): void
    {
        $review = $this->review();
        if ($review === null) {
            return;
        }

        try {
            $writeback->push($organisation, $review, $part);
            $this->setError($review, $part, null);
        } catch (XeroReauthorizationRequiredException $e) {
            // An admin may have reconnected while this push was in flight with the old token. The
            // reconnect retry already ran, so try again with the restored tokens instead of recording a stale error.
            if ($this->retryIfReconnected($part)) {
                return;
            }

            // Expected until an admin reconnects Xero: no stack trace, and the review shows the reason.
            Log::warning('Xero line review write-back skipped: reauthorization required', [
                'organisation_id' => $this->organisationId,
            ]);
            $this->setError($review, $part, $e->getMessage());

            // A reconnect between the check above and the error being recorded didn't find it to retry.
            $this->retryIfReconnected($part);
        } catch (\Throwable $e) {
            Log::warning('Xero line review write-back failed', [
                'organisation_id' => $this->organisationId,
                'source_kind' => $this->sourceKind,
                'parent_transaction_id' => $this->parentTransactionId,
                'line_item_id' => $this->lineItemId,
                'part' => $part->value,
                'exception' => $e,
            ]);
            if ($part === LineReviewPush::Invoicing) {
                $review->finishInvoicingPush();
            }
            $this->setError($review, $part, Str::limit($e->getMessage(), 2000));
        }
    }

    /**
     * The queue gave up on this job, for example because it waited too long. Show that on the line, as
     * nothing else will send the change, unless a later push already has.
     */
    public function failed(?\Throwable $e): void
    {
        $writeback = app(XeroLineReviewWritebackService::class);

        // Locked, so that a push finishing right now can't have its result replaced by this error.
        DB::transaction(function () use ($writeback): void {
            $review = $this->review(lock: true);
            if ($review === null) {
                return;
            }

            foreach (LineReviewPush::parts($this->only) as $part) {
                $unsent = match ($part) {
                    LineReviewPush::Invoicing => $review->invoicing_push_pending_at !== null,
                    LineReviewPush::Note => $writeback->hasUnsentNote($review),
                };
                // Reconnecting Xero sends it, and finds it by this error.
                $waitsForReconnect = $review->{$part->errorColumn()} === XeroReauthorizationRequiredException::MESSAGE
                    && ! $this->isConnected();
                if ($unsent && ! $waitsForReconnect) {
                    $this->setError($review, $part, self::GAVE_UP_MESSAGE);
                }
            }
        });
    }

    private function review(bool $lock = false): ?LineReview
    {
        return LineReview::withoutGlobalScopes()
            ->where('organisation_id', $this->organisationId)
            ->where('source_kind', $this->sourceKind)
            ->where('parent_transaction_id', $this->parentTransactionId)
            ->where('line_item_id', $this->lineItemId)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    private function isConnected(): bool
    {
        return XeroConnection::withoutGlobalScopes()
            ->where('organisation_id', $this->organisationId)
            ->whereNull('reauthorization_required_at')
            ->exists();
    }

    private function retryIfReconnected(LineReviewPush $part): bool
    {
        if (! $this->isConnected() || $this->reauthRetries >= self::MAX_REAUTH_RETRIES) {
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
            $part,
        )->delay(10);

        return true;
    }

    private function setError(LineReview $review, LineReviewPush $part, ?string $message): void
    {
        $review->refresh();
        $review->forceFill([$part->errorColumn() => $message])->saveQuietly();
    }
}
