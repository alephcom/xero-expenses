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
        $email = InboundEmail::withoutGlobalScopes()->find($this->inboundEmailId);

        if ($email === null || $email->status !== InboundEmail::STATUS_RECEIVED) {
            return;
        }

        OrganisationContext::set($email->organisation_id);

        $intake->process($email);
    }

    public function failed(?Throwable $e): void
    {
        InboundEmail::withoutGlobalScopes()
            ->whereKey($this->inboundEmailId)
            ->where('status', InboundEmail::STATUS_RECEIVED)
            ->update(['status' => InboundEmail::STATUS_FAILED, 'reason' => __('The message could not be processed.'), 'updated_at' => now()]);
    }
}
