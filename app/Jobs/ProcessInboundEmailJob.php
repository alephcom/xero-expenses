<?php

namespace App\Jobs;

use App\Models\InboundEmail;
use App\Services\InboundEmail\EmailIntake;
use App\Support\OrganisationContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class ProcessInboundEmailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $maxExceptions = 3;

    public int $timeout = 300;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $inboundEmailId)
    {
        $this->onQueue((string) config('services.anthropic.queue'));
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->inboundEmailId))->releaseAfter(60)->expireAfter($this->timeout + 30)];
    }

    public function handle(EmailIntake $intake): void
    {
        // Claimed before any work, so it is not expired or discarded while being processed. A row
        // already marked as processing was left by a worker that died; the lock keeps out live ones.
        $claimed = InboundEmail::withoutGlobalScopes()
            ->whereKey($this->inboundEmailId)
            ->whereIn('status', [InboundEmail::STATUS_RECEIVED, InboundEmail::STATUS_PROCESSING])
            ->update(['status' => InboundEmail::STATUS_PROCESSING, 'updated_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $email = InboundEmail::withoutGlobalScopes()->findOrFail($this->inboundEmailId);
        OrganisationContext::set($email->organisation_id);

        try {
            $intake->process($email);
        } catch (Throwable $e) {
            // Waiting again until the queue retries it.
            InboundEmail::withoutGlobalScopes()
                ->whereKey($email->id)
                ->where('status', InboundEmail::STATUS_PROCESSING)
                ->update(['status' => InboundEmail::STATUS_RECEIVED, 'updated_at' => now()]);

            throw $e;
        }
    }

    public function failed(?Throwable $e): void
    {
        InboundEmail::withoutGlobalScopes()
            ->whereKey($this->inboundEmailId)
            ->whereIn('status', [InboundEmail::STATUS_RECEIVED, InboundEmail::STATUS_PROCESSING])
            ->update(['status' => InboundEmail::STATUS_FAILED, 'reason' => __('The message could not be processed.'), 'updated_at' => now()]);
    }
}
