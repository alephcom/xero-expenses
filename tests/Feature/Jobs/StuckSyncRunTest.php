<?php

namespace Tests\Feature\Jobs;

use App\Exceptions\SyncRequestRefusedException;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\User;
use App\Services\ExpenseReview\SyncRequester;
use App\Services\Xero\XeroApiClient;
use App\Services\Xero\XeroSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class StuckSyncRunTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organisation = Organisation::create(['name' => 'Acme', 'slug' => 'acme', 'xero_tenant_id' => (string) Str::uuid()]);
    }

    public function test_a_sync_the_queue_did_not_accept_does_not_block_the_next_one(): void
    {
        // Like Redis or SQS being down: the job is handed over only once the run is saved, and that fails.
        config([
            'queue.default' => 'broken',
            'queue.connections.broken' => ['driver' => 'database', 'table' => 'missing', 'queue' => 'default', 'after_commit' => true],
        ]);

        foreach ([1, 2] as $attempt) {
            try {
                app(SyncRequester::class)->request($this->organisation, User::factory()->create(), '2026-11-01', '2026-11-30');
                $this->fail('The request should have been refused.');
            } catch (SyncRequestRefusedException $e) {
                $this->assertStringContainsString('did not start', $e->getMessage());
            }
        }

        $this->assertSame([SyncRun::STATUS_FAILED, SyncRun::STATUS_FAILED], SyncRun::withoutGlobalScopes()->pluck('status')->all());
    }

    public function test_a_run_given_up_on_just_before_it_starts_stays_failed(): void
    {
        $run = SyncRun::create([
            'organisation_id' => $this->organisation->id, 'status' => SyncRun::STATUS_QUEUED, 'started_at' => now(),
            'date_from' => '2026-11-01', 'date_to' => '2026-11-30',
        ]);
        SyncRun::retrieved(fn () => SyncRun::withoutGlobalScopes()->whereKey($run->id)->toBase()->update(['status' => SyncRun::STATUS_FAILED]));

        // The mock refuses any call to Xero.
        $sync = new XeroSyncService(Mockery::mock(XeroApiClient::class));
        try {
            $sync->sync($this->organisation, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'), $run->id);
            $this->fail('The run should not have started.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Sync run is not in queued state.', $e->getMessage());
        }

        $this->assertSame(SyncRun::STATUS_FAILED, $run->fresh()->status);
    }
}
