<?php

namespace App\Console\Commands;

use App\Exceptions\XeroReauthorizationRequiredException;
use App\Jobs\Middleware\XeroOrganisationLock;
use App\Jobs\SyncXeroOrganisationJob;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Xero\XeroSyncService;
use App\Support\OrganisationContext;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SyncXeroOrganisationCommand extends Command
{
    protected $signature = 'xero:sync {organisation : Organisation public_id (ULID) or legacy slug} {--from=} {--to=} {--queue : Dispatch to the queue} {--acting-user= : User ID performing this sync (must be a member of the organisation)}';

    protected $description = 'Sync Xero accounts, contacts, SPEND and ACCPAY expense lines, and linked transactions.';

    public function handle(XeroSyncService $sync): int
    {
        $key = $this->argument('organisation');
        $organisation = Organisation::where('public_id', $key)
            ->orWhere('slug', $key)
            ->firstOrFail();
        $defaults = SyncXeroOrganisationJob::defaultRange();
        $from = $this->option('from') ?? $defaults['dateFrom'];
        $to = $this->option('to') ?? $defaults['dateTo'];

        $actingUserId = (int) ($this->option('acting-user') ?? 0);
        if ($actingUserId < 1) {
            $this->components->error('The --acting-user option is required: pass a user ID that belongs to this organisation (see users table).');

            return self::FAILURE;
        }

        if (! $organisation->users()->where('users.id', $actingUserId)->exists()) {
            $this->components->error('That user is not a member of this organisation.');

            return self::FAILURE;
        }

        if ($organisation->isSuspended() || User::query()->find($actingUserId)?->isSuspended()) {
            $this->components->error('This organisation or user is suspended.');

            return self::FAILURE;
        }

        if ($this->option('queue')) {
            SyncXeroOrganisationJob::dispatch($organisation->id, $from, $to, $actingUserId);
            $this->components->info('Sync queued.');

            return self::SUCCESS;
        }

        // The same lock queued syncs and write-backs take, so two never change the organisation's data at once.
        $timeout = (new SyncXeroOrganisationJob($organisation->id, $from, $to, $actingUserId))->timeout;
        $overlap = XeroOrganisationLock::for($organisation->id, $timeout);
        $lock = Cache::lock($overlap->getLockKey($this), $overlap->expiresAfter);

        if (! $lock->get()) {
            $this->components->error('Another Xero sync or update is running for this organisation. Try again shortly.');

            return self::FAILURE;
        }

        OrganisationContext::set($organisation->id);

        try {
            $sync->sync($organisation, Carbon::parse($from), Carbon::parse($to));
        } catch (XeroReauthorizationRequiredException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        $this->components->info('Sync completed.');

        return self::SUCCESS;
    }
}
