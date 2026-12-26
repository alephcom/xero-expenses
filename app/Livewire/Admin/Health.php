<?php

namespace App\Livewire\Admin;

use App\Enums\LineReviewPush;
use App\Enums\OrganisationRole;
use App\Exceptions\SyncRequestRefusedException;
use App\Jobs\AttachDocumentJob;
use App\Jobs\ExtractDocumentJob;
use App\Jobs\ProcessInboundEmailJob;
use App\Jobs\SyncXeroOrganisationJob;
use App\Models\AdminAuditEntry;
use App\Models\Document;
use App\Models\InboundEmail;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\XeroConnection;
use App\Models\XeroPublication;
use App\Services\Documents\Extraction\QueueExtraction;
use App\Services\ExpenseReview\SyncRequester;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class Health extends AdminPage
{
    private const LIMIT = 50;

    /**
     * These record the failure on their own row, so replaying the job would do nothing or fail again.
     * They are retried from the sections above, or by members.
     */
    private const NOT_REPLAYABLE = [
        AttachDocumentJob::class,
        ExtractDocumentJob::class,
        ProcessInboundEmailJob::class,
        SyncXeroOrganisationJob::class,
    ];

    /** Syncs again as one of the organisation's own admins, as a sync always runs for a member. */
    public function retrySync(int $runId, SyncRequester $requester): void
    {
        $this->resetMessages();
        $run = SyncRun::withoutGlobalScopes()->where('status', SyncRun::STATUS_FAILED)->findOrFail($runId);
        $organisation = Organisation::query()->whereNull('suspended_at')->findOrFail($run->organisation_id);
        $member = $organisation->users()
            ->wherePivot('role', OrganisationRole::Admin->value)
            ->whereNull('users.suspended_at')
            ->first();

        if ($member === null) {
            $this->addError('health', __(':org has no active admin to sync as.', ['org' => $organisation->name]));

            return;
        }

        $range = SyncXeroOrganisationJob::defaultRange();

        try {
            $requester->request(
                $organisation,
                $member,
                $run->date_from?->toDateString() ?? $range['dateFrom'],
                $run->date_to?->toDateString() ?? $range['dateTo'],
            );
        } catch (SyncRequestRefusedException $e) {
            $this->addError('health', $e->getMessage());

            return;
        }

        $this->done('sync.retried', "Retried the sync for {$organisation->name}.", __('Sync queued.'));
    }

    public function retryEmail(int $id): void
    {
        $this->resetMessages();

        $claimed = InboundEmail::withoutGlobalScopes()
            ->whereKey($id)
            ->where('status', InboundEmail::STATUS_FAILED)
            ->update(['status' => InboundEmail::STATUS_RECEIVED, 'reason' => null, 'updated_at' => now()]) === 1;

        if ($claimed) {
            try {
                ProcessInboundEmailJob::dispatch($id);
            } catch (Throwable $e) {
                // Back to failed, so it stays listed and can be retried.
                InboundEmail::withoutGlobalScopes()->whereKey($id)->where('status', InboundEmail::STATUS_RECEIVED)
                    ->update(['status' => InboundEmail::STATUS_FAILED, 'reason' => __('The message could not be queued.')]);

                throw $e;
            }
        }

        if ($claimed) {
            $this->done('email.retried', "Retried inbound email #{$id}.", __('Email queued.'));
        }
    }

    public function retryDocument(int $id, QueueExtraction $queue): void
    {
        $this->resetMessages();
        $document = Document::withoutGlobalScopes()->where('status', Document::STATUS_FAILED)->findOrFail($id);

        if (! $queue($document)) {
            $this->addError('health', __('Document reading is not set up, or the document is already queued.'));

            return;
        }

        $this->done('document.retried', "Retried reading document #{$id}.", __('Document queued.'));
    }

    public function retryJob(string $uuid): void
    {
        $this->resetMessages();
        abort_unless($this->isReplayable($this->failedJob($uuid)->payload), 403);
        Artisan::call('queue:retry', ['id' => [$uuid]]);

        $this->done('job.retried', "Retried failed job {$uuid}.", __('Job queued again.'));
    }

    public function forgetJob(string $uuid): void
    {
        $this->resetMessages();
        $this->failedJob($uuid);
        Artisan::call('queue:forget', ['id' => $uuid]);

        $this->done('job.deleted', "Deleted failed job {$uuid}.", __('Job deleted.'));
    }

    public function render(): View
    {
        $oldest = DB::table('jobs')->min('created_at');

        return view('livewire.admin.health', [
            'organisationNames' => Organisation::query()->pluck('name', 'id'),
            'waitingJobs' => DB::table('jobs')->count(),
            'oldestWaiting' => $oldest === null ? null : Carbon::createFromTimestamp($oldest),
            'connections' => XeroConnection::withoutGlobalScopes()->whereNotNull('reauthorization_required_at')->get(),
            // Only organisations whose latest sync failed; an earlier failure that has since worked is done with.
            'syncs' => SyncRun::withoutGlobalScopes()
                ->whereIn('id', SyncRun::withoutGlobalScopes()->selectRaw('MAX(id)')->groupBy('organisation_id'))
                ->where('status', SyncRun::STATUS_FAILED)
                ->latest('id')->limit(self::LIMIT)->get(),
            'emails' => InboundEmail::withoutGlobalScopes()
                ->whereNotNull('organisation_id')
                ->where('status', InboundEmail::STATUS_FAILED)
                ->latest('id')->limit(self::LIMIT)->get(),
            'documents' => Document::withoutGlobalScopes()
                ->where('status', Document::STATUS_FAILED)
                ->latest('id')->limit(self::LIMIT)->get(),
            // Counts only: these messages can quote the customer's data.
            'attachFailures' => $this->countByOrganisation(
                XeroPublication::withoutGlobalScopes()->where('status', XeroPublication::STATUS_FAILED)),
            'pushFailures' => $this->countByOrganisation(
                LineReview::withoutGlobalScopes()->where(fn ($query) => $query
                    ->whereNotNull(LineReviewPush::Invoicing->errorColumn())
                    ->orWhereNotNull(LineReviewPush::Note->errorColumn()))),
            'failedJobs' => $this->failedJobs(),
            'sentryUrl' => config('services.sentry_dashboard_url'),
        ]);
    }

    /** @return Collection<int, int> organisation id => count */
    private function countByOrganisation($query): Collection
    {
        return $query->selectRaw('organisation_id, COUNT(*) as total')->groupBy('organisation_id')->toBase()->get()
            ->pluck('total', 'organisation_id');
    }

    /**
     * The job and exception classes only. Payloads and messages can hold customer data.
     *
     * @return Collection<int, array{uuid: string, name: string, exception: string, failed_at: string, replayable: bool}>
     */
    private function failedJobs(): Collection
    {
        return DB::table(config('queue.failed.table', 'failed_jobs'))->orderByDesc('id')->limit(self::LIMIT)->get()
            ->map(fn (object $job): array => [
                'uuid' => $job->uuid,
                'name' => class_basename((string) (json_decode($job->payload, true)['displayName'] ?? 'Job')),
                'exception' => class_basename(Str::before(Str::before($job->exception, ':'), ' ')),
                'failed_at' => $job->failed_at,
                'replayable' => $this->isReplayable($job->payload),
            ]);
    }

    private function failedJob(string $uuid): object
    {
        return DB::table(config('queue.failed.table', 'failed_jobs'))->where('uuid', $uuid)->first() ?? abort(404);
    }

    private function isReplayable(string $payload): bool
    {
        return ! in_array(json_decode($payload, true)['displayName'] ?? null, self::NOT_REPLAYABLE, true);
    }

    private function resetMessages(): void
    {
        $this->successMessage = null;
        $this->resetErrorBag();
    }

    private function done(string $action, string $summary, string $message): void
    {
        AdminAuditEntry::record($action, $summary);
        $this->successMessage = $message;
    }
}
