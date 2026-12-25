<?php

namespace Tests\Feature\Xero;

use App\Enums\LineReviewPush;
use App\Enums\OrganisationRole;
use App\Exceptions\XeroReauthorizationRequiredException;
use App\Jobs\PushLineReviewToXeroJob;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\User;
use App\Models\XeroConnection;
use App\Services\Xero\XeroOAuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class XeroOAuthConnectExistingOrganisationTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $organisation;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organisation = Organisation::create([
            'name' => 'Existing Org',
            'slug' => 'existing-org',
            'xero_tenant_id' => (string) Str::uuid(),
            'oauth_batch_id' => 'admin-batch',
        ]);

        $this->admin = User::factory()->create();
        $this->organisation->users()->attach($this->admin->id, ['role' => OrganisationRole::Admin->value]);

        XeroConnection::withoutGlobalScopes()->create([
            'organisation_id' => $this->organisation->id,
            'access_token' => 'admin-access',
            'refresh_token' => 'admin-refresh',
            'expires_at' => now()->addHour(),
            'token_type' => 'Bearer',
        ]);
    }

    private function connectAs(User $user): void
    {
        $state = Str::random(40);

        $mock = Mockery::mock(XeroOAuthService::class);
        $mock->shouldReceive('exchangeCode')->once()->andReturn([
            'access_token' => 'new-access',
            'refresh_token' => 'new-refresh',
            'expires_in' => 1800,
        ]);
        $mock->shouldReceive('fetchConnections')->once()->andReturn([[
            'tenantId' => $this->organisation->xero_tenant_id,
            'tenantType' => 'ORGANISATION',
            'tenantName' => 'Renamed By Connector',
        ]]);
        $this->app->instance(XeroOAuthService::class, $mock);

        $this->actingAs($user)
            ->withSession(['xero_oauth_state' => $state, 'xero_oauth_user_id' => $user->id])
            ->get(route('xero.callback', ['code' => 'code', 'state' => $state]))
            ->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_non_admin_connecting_existing_tenant_leaves_organisation_untouched(): void
    {
        $outsider = User::factory()->create();

        $this->connectAs($outsider);

        $org = $this->organisation->fresh();
        $this->assertSame('admin-batch', $org->oauth_batch_id);
        $this->assertSame('Existing Org', $org->name);
        $this->assertFalse($outsider->isMemberOf($org));

        $connection = XeroConnection::withoutGlobalScopes()->where('organisation_id', $org->id)->firstOrFail();
        $this->assertSame('admin-access', $connection->access_token);
        $this->assertSame('admin-refresh', $connection->refresh_token);
    }

    public function test_admin_reconnecting_existing_tenant_moves_it_to_the_new_batch(): void
    {
        $this->connectAs($this->admin);

        $org = $this->organisation->fresh();
        $this->assertNotSame('admin-batch', $org->oauth_batch_id);
        $this->assertSame('Renamed By Connector', $org->name);

        $connection = XeroConnection::withoutGlobalScopes()->where('organisation_id', $org->id)->firstOrFail();
        $this->assertSame('new-refresh', $connection->refresh_token);
    }

    public function test_admin_reconnect_clears_flag_and_retries_reauth_failed_pushes(): void
    {
        Queue::fake();

        XeroConnection::withoutGlobalScopes()->where('organisation_id', $this->organisation->id)
            ->update(['reauthorization_required_at' => now()]);
        LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $this->organisation->id, 'source_kind' => 'spend',
            'parent_transaction_id' => 'p', 'line_item_id' => 'l',
            'xero_push_error' => XeroReauthorizationRequiredException::MESSAGE,
        ]);
        LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $this->organisation->id, 'source_kind' => 'spend',
            'parent_transaction_id' => 'p2', 'line_item_id' => 'l2',
            'xero_push_error' => 'Some other error',
        ]);

        LineReview::withoutGlobalScopes()->forceCreate([
            'organisation_id' => $this->organisation->id, 'source_kind' => 'spend',
            'parent_transaction_id' => 'p3', 'line_item_id' => 'l3',
            'xero_push_error' => XeroReauthorizationRequiredException::MESSAGE,
        ]);

        $this->connectAs($this->admin);

        $connection = XeroConnection::withoutGlobalScopes()->where('organisation_id', $this->organisation->id)->firstOrFail();
        $this->assertFalse($connection->needsReauthorization());
        Queue::assertPushed(PushLineReviewToXeroJob::class, 2);
        Queue::assertPushed(
            PushLineReviewToXeroJob::class,
            fn ($j) => $j->parentTransactionId === 'p',
        );
        // Staggered so they don't queue behind one another's lock hold.
        Queue::assertPushed(
            PushLineReviewToXeroJob::class,
            fn ($j) => $j->delay === 6,
        );
    }

    public function test_reconnecting_retries_only_the_parts_that_needed_it(): void
    {
        Queue::fake();
        $reauth = XeroReauthorizationRequiredException::MESSAGE;
        foreach ([[$reauth, 'Note refused'], ['Link refused', $reauth], [$reauth, $reauth], ['Link refused', 'Note refused']] as $i => [$invoicing, $note]) {
            LineReview::withoutGlobalScopes()->forceCreate([
                'organisation_id' => $this->organisation->id, 'source_kind' => 'spend',
                'parent_transaction_id' => 'p'.$i, 'line_item_id' => 'l',
                'xero_push_error' => $invoicing, 'xero_note_push_error' => $note,
            ]);
        }

        $this->connectAs($this->admin);

        $retried = Queue::pushed(PushLineReviewToXeroJob::class)->mapWithKeys(fn ($j) => [$j->parentTransactionId => $j->only])->all();
        $this->assertSame(['p0' => LineReviewPush::Invoicing, 'p1' => LineReviewPush::Note, 'p2' => null], $retried);
    }

    public function test_reconnecting_protects_unsent_changes_before_syncs_can_run_again(): void
    {
        Queue::fake();
        $this->freezeSecond();

        foreach ([now()->subDay(), null] as $i => $pendingAt) {
            LineReview::withoutGlobalScopes()->forceCreate([
                'organisation_id' => $this->organisation->id, 'source_kind' => 'spend',
                'parent_transaction_id' => 'p'.$i, 'line_item_id' => 'l',
                'invoicing_push_pending_at' => $pendingAt,
                'xero_push_error' => XeroReauthorizationRequiredException::MESSAGE,
            ]);
        }
        $whenTokensAreSaved = null;
        XeroConnection::saving(function () use (&$whenTokensAreSaved): void {
            $whenTokensAreSaved = LineReview::withoutGlobalScopes()->orderBy('id')->get()->pluck('invoicing_push_pending_at')->all();
        });

        $this->connectAs($this->admin);

        // Two retries, six seconds apart.
        $this->assertEquals([now()->addSeconds(12), null], $whenTokensAreSaved);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
