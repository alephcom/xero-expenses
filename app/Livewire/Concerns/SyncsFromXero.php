<?php

namespace App\Livewire\Concerns;

use App\Exceptions\SyncRequestRefusedException;
use App\Models\SyncRun;
use App\Services\ExpenseReview\SyncRequester;

/** "Refresh from Xero" for the workspace pages. */
trait SyncsFromXero
{
    public ?int $activeSyncRunId = null;

    /** @return array{0: string, 1: string} The dates a refresh covers */
    abstract protected function syncRange(): array;

    abstract protected function syncReturnUrl(): string;

    private function isValidDateString(string $value): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }

        $d = \DateTimeImmutable::createFromFormat('Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value;
    }

    private function hydrateActiveSyncRunFromDatabase(): void
    {
        SyncRun::failStaleRuns($this->organisation->id);

        $run = SyncRun::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->whereIn('status', [SyncRun::STATUS_QUEUED, SyncRun::STATUS_RUNNING])
            ->orderByDesc('id')
            ->first();

        if ($run !== null) {
            $this->activeSyncRunId = $run->id;
        }
    }

    public function requestSync(SyncRequester $syncs): void
    {
        $this->authorize('sync', $this->organisation);
        [$from, $to] = $this->syncRange();

        if (! $this->isValidDateString($from) || ! $this->isValidDateString($to)) {
            session()->flash('sync_status_warning', __('Choose a valid date range before syncing.'));

            return;
        }

        try {
            $run = $syncs->request($this->organisation, auth()->user(), $from, $to);
        } catch (SyncRequestRefusedException $e) {
            session()->flash('sync_status_warning', $e->getMessage());

            return;
        }

        $this->activeSyncRunId = $run->id;
        session()->flash('status', __('Sync started. This page will refresh when it finishes.'));
    }

    public function pollSyncStatus(): void
    {
        $this->authorize('view', $this->organisation);

        if ($this->activeSyncRunId === null) {
            return;
        }

        $run = SyncRun::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->whereKey($this->activeSyncRunId)
            ->first();

        if ($run === null) {
            $this->activeSyncRunId = null;

            return;
        }

        if ($run->status === SyncRun::STATUS_COMPLETED) {
            $this->activeSyncRunId = null;
            $this->redirect($this->syncReturnUrl(), navigate: true);

            return;
        }

        if ($run->status === SyncRun::STATUS_FAILED) {
            session()->flash('sync_error', $run->error_message ?? __('Sync failed.'));
            $this->activeSyncRunId = null;
        }
    }

    public function labelForSyncStep(?string $step): string
    {
        return match ($step) {
            'queued' => __('Waiting for worker…'),
            'organisation' => __('Syncing organisation details…'),
            'accounts' => __('Syncing accounts…'),
            'contacts' => __('Syncing contacts…'),
            'expense_lines' => __('Syncing expense lines…'),
            'linked_transactions' => __('Syncing linked transactions…'),
            null => __('Starting…'),
            default => __('Working…'),
        };
    }
}
