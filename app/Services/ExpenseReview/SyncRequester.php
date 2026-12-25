<?php

namespace App\Services\ExpenseReview;

use App\Exceptions\SyncRequestRefusedException;
use App\Jobs\SyncXeroOrganisationJob;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Starts a queued Xero sync, one at a time per organisation. Callers must authorize the user first.
 */
class SyncRequester
{
    public const MAX_RANGE_DAYS = 366;

    /**
     * @param  string  $dateFrom  valid Y-m-d date
     * @param  string  $dateTo  valid Y-m-d date
     *
     * @throws SyncRequestRefusedException
     */
    public function request(Organisation $organisation, User $user, string $dateFrom, string $dateTo): SyncRun
    {
        $this->ensureRangeAllowed($dateFrom, $dateTo);

        // Hold a short lock so a double-click can't pass the in-progress check twice.
        $lock = Cache::lock('sync-request:'.$organisation->id, 10);
        if (! $lock->get()) {
            throw new SyncRequestRefusedException(__('A sync is already in progress for this organisation.'));
        }

        try {
            SyncRun::failStaleRuns($organisation->id);

            if (SyncRun::withoutGlobalScopes()
                ->where('organisation_id', $organisation->id)
                ->whereIn('status', [SyncRun::STATUS_QUEUED, SyncRun::STATUS_RUNNING])
                ->exists()) {
                throw new SyncRequestRefusedException(__('A sync is already in progress for this organisation.'));
            }

            $run = SyncRun::create([
                'organisation_id' => $organisation->id,
                'status' => SyncRun::STATUS_QUEUED,
                'started_at' => now(),
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'meta' => ['step' => 'queued'],
            ]);
        } finally {
            $lock->release();
        }

        SyncXeroOrganisationJob::dispatch($organisation->id, $dateFrom, $dateTo, $user->id, $run->id);

        return $run;
    }

    /**
     * @throws SyncRequestRefusedException
     */
    public function ensureRangeAllowed(string $dateFrom, string $dateTo): void
    {
        if ($dateFrom > $dateTo) {
            throw new SyncRequestRefusedException(__('Choose a valid date range before syncing.'));
        }

        if (Carbon::parse($dateFrom)->diffInDays(Carbon::parse($dateTo)) > self::MAX_RANGE_DAYS) {
            throw new SyncRequestRefusedException(__('Sync up to :days days at a time.', ['days' => self::MAX_RANGE_DAYS]));
        }
    }
}
