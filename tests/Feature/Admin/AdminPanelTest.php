<?php

namespace Tests\Feature\Admin;

use App\Jobs\ExtractDocumentJob;
use App\Jobs\ProcessInboundEmailJob;
use App\Jobs\PushLineReviewToXeroJob;
use App\Jobs\SyncXeroOrganisationJob;
use App\Livewire\Admin\Access;
use App\Livewire\Admin\Health;
use App\Livewire\Admin\Organisations;
use App\Livewire\Admin\Users;
use App\Livewire\Org\ExpenseLineReview;
use App\Models\AdminAuditEntry;
use App\Models\AppSetting;
use App\Models\InboundEmail;
use App\Models\Invitation;
use App\Models\LineReview;
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\User;
use App\Support\SentryScrubber;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = ['overview', 'organisations', 'users', 'access', 'health', 'activity'];

    public function test_only_global_admins_can_open_the_admin_pages(): void
    {
        $admin = $this->admin();
        $member = User::factory()->create();
        $this->org($member);

        foreach (self::PAGES as $page) {
            $this->get(route('admin.'.$page))->assertRedirect(route('login'));
        }
        foreach (self::PAGES as $page) {
            $this->actingAs($member)->get(route('admin.'.$page))->assertForbidden();
            $this->actingAs($admin)->get(route('admin.'.$page))->assertOk();
        }

        foreach ([Access::class, Health::class, Organisations::class, Users::class] as $component) {
            Livewire::actingAs($member)->test($component)->assertForbidden();
        }
    }

    public function test_an_admin_who_is_demoted_cannot_keep_using_an_open_page(): void
    {
        $admin = $this->admin();
        $page = Livewire::actingAs($admin)->test(Access::class);
        $admin->forceFill(['is_admin' => false])->save();

        $page->call('setOpenSignup', true)->assertForbidden();
    }

    public function test_open_signup_setting_overrides_the_environment(): void
    {
        config(['services.xero.allow_open_signup' => true]);
        $this->assertTrue(AppSetting::openSignup());

        Livewire::actingAs($this->admin())->test(Access::class)->call('setOpenSignup', false);
        $this->assertFalse(AppSetting::openSignup());
        $this->assertSame('signup.closed', AdminAuditEntry::query()->sole()->action);

        config(['services.xero.allow_open_signup' => false]);
        AppSetting::setOpenSignup(true);
        $this->assertTrue(AppSetting::openSignup());
    }

    public function test_a_new_customer_can_be_invited_resent_and_accepted(): void
    {
        Notification::fake();
        $page = Livewire::actingAs($this->admin())->test(Access::class)
            ->set('email', 'New@Example.com')
            ->call('invite')
            ->assertHasNoErrors();

        $invitation = Invitation::query()->sole();
        $this->assertNull($invitation->organisation_id);
        $this->assertSame('new@example.com', $invitation->email);

        $page->call('resend', $invitation->id)->assertHasNoErrors();

        $customer = User::factory()->create(['email' => 'new@example.com']);
        $invitation->fresh()->acceptFor($customer);

        $this->assertNotNull($invitation->fresh()->accepted_at);
        $this->assertTrue($customer->canConnectXero());
    }

    public function test_a_new_customer_can_connect_xero_despite_being_a_reviewer_elsewhere(): void
    {
        $customer = User::factory()->create();
        $plain = Invitation::issue(null, $customer->email, 'reviewer', $this->admin());
        Invitation::findValidByPlainToken($plain)->acceptFor($customer);

        $elsewhere = $this->org(User::factory()->create());
        $elsewhere->users()->attach($customer->id, ['role' => 'reviewer']);

        $this->assertTrue($customer->fresh()->canConnectXero());
        $this->actingAs($customer->fresh())->get(route('dashboard'))->assertSee('Connect Xero');

        Http::fake([
            'identity.xero.com/*' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 1800]),
            'api.xero.com/connections' => Http::response([['tenantType' => 'ORGANISATION', 'tenantId' => (string) Str::uuid(), 'tenantName' => 'Own Ltd']]),
        ]);
        $this->actingAs($customer->fresh())
            ->withSession(['xero_oauth_state' => 's', 'xero_oauth_user_id' => $customer->id])
            ->get(route('xero.callback', ['code' => 'c', 'state' => 's']))
            ->assertRedirect(route('dashboard'));

        $this->assertFalse($customer->fresh()->awaiting_own_organisation);
        $this->assertTrue($customer->fresh()->canConnectXero());
    }

    public function test_suspending_an_organisation_removes_access_until_restored(): void
    {
        $member = User::factory()->create();
        $org = $this->org($member);
        $open = Livewire::actingAs($member)->test(ExpenseLineReview::class, ['organisation' => $org]);
        $page = Livewire::actingAs($this->admin())->test(Organisations::class);

        $page->call('suspend', $org->id);

        $this->actingAs($member)->get(route('orgs.expenses', $org))->assertForbidden();
        $this->actingAs($member)->get(route('orgs.documents', $org))->assertForbidden();
        $this->actingAs($member)->get(route('dashboard'))->assertOk()->assertSee('suspended');
        foreach (['view', 'sync', 'invite', 'manageXeroConnection', 'updateReviews'] as $ability) {
            $this->assertFalse($member->can($ability, $org->fresh()), $ability);
        }

        Livewire::actingAs($this->admin())->test(Organisations::class)->call('restore', $org->id);
        $this->assertTrue($member->can('view', $org->fresh()));
    }

    public function test_a_sync_queued_before_suspension_does_not_reach_xero(): void
    {
        Http::fake();
        $member = User::factory()->create();
        $org = $this->org($member);
        $run = $this->failedRun($org, SyncRun::STATUS_QUEUED);
        $org->forceFill(['suspended_at' => now()])->save();

        SyncXeroOrganisationJob::dispatchSync($org->id, '2026-01-01', '2026-01-31', $member->id, $run->id);

        Http::assertNothingSent();
        $this->assertSame(SyncRun::STATUS_FAILED, SyncRun::withoutGlobalScopes()->find($run->id)->status);
    }

    public function test_a_suspended_user_is_signed_out(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin());
        Livewire::test(Users::class)->call('suspend', $user->id);
        $this->assertTrue($user->fresh()->isSuspended());

        $this->actingAs($user->fresh())->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_global_admins_cannot_be_suspended(): void
    {
        $admin = $this->admin();
        $other = $this->admin();

        Livewire::actingAs($admin)->test(Users::class)->call('suspend', $other->id)->assertForbidden();
        $this->assertFalse($other->fresh()->isSuspended());
    }

    public function test_health_page_retries_failures_without_showing_email_contents(): void
    {
        Queue::fake();
        $member = User::factory()->create();
        $org = $this->org($member);
        $run = $this->failedRun($org);
        $email = InboundEmail::create([
            'organisation_id' => $org->id, 'delivery_key' => 'k1', 'recipient' => 'a@in.example.com',
            'subject' => 'Secret supplier invoice', 'status' => InboundEmail::STATUS_FAILED, 'raw_path' => 'x', 'size' => 1,
        ]);

        Livewire::actingAs($this->admin())->test(Health::class)
            ->assertSee($org->name)
            ->assertDontSee('Secret supplier')
            ->call('retrySync', $run->id)
            ->assertHasNoErrors()
            ->call('retryEmail', $email->id);

        Queue::assertPushed(SyncXeroOrganisationJob::class, fn ($job) => $job->initiatedByUserId === $member->id);
        Queue::assertPushed(ProcessInboundEmailJob::class);
    }

    public function test_failed_jobs_are_listed_by_class_only_and_can_be_deleted(): void
    {
        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'failed_at' => now(),
            'payload' => json_encode(['displayName' => SyncXeroOrganisationJob::class]),
            'exception' => 'RuntimeException: Secret amount 42.00 in /app/x.php',
        ]);

        Livewire::actingAs($this->admin())->test(Health::class)
            ->assertSee('SyncXeroOrganisationJob')
            ->assertSee('RuntimeException')
            ->assertDontSee('Secret amount')
            ->call('forgetJob', $uuid);

        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_sentry_events_lose_request_data_and_invite_tokens(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://app.test/invite/s3cret?code=abc', 'data' => ['amount' => 1], 'query_string' => 'code=abc']);

        $this->assertSame(['url' => 'https://app.test/invite/[removed]'], SentryScrubber::beforeSend($event)->getRequest());
    }

    public function test_health_counts_only_reviews_that_failed_to_send(): void
    {
        $org = $this->org(User::factory()->create());
        $this->review($org, 'l1');
        $page = Livewire::actingAs($this->admin())->test(Health::class)->assertDontSee('1 line change');

        $this->review($org, 'l2', ['xero_push_error' => 'Nope']);
        $page->call('$refresh')->assertSee('1 line change');
    }

    public function test_suspension_keeps_an_unsent_change_and_restoring_sends_it(): void
    {
        Queue::fake();
        $org = $this->org(User::factory()->create());
        $review = $this->review($org, 'l1', ['invoicing_push_pending_at' => now()]);
        $org->forceFill(['suspended_at' => now()])->save();

        app()->call([new PushLineReviewToXeroJob($org->id, 'spend', 'p1', 'l1'), 'handle']);
        $this->assertNotNull($review->fresh()->invoicing_push_pending_at);

        Livewire::actingAs($this->admin())->test(Organisations::class)->call('restore', $org->id);
        Queue::assertPushed(PushLineReviewToXeroJob::class);
    }

    public function test_a_session_idle_through_a_suspension_stays_signed_out(): void
    {
        $user = User::factory()->create();
        $page = Livewire::actingAs($this->admin())->test(Users::class);
        $page->call('suspend', $user->id)->call('restore', $user->id);

        $this->actingAs($user->fresh())->get(route('dashboard'))->assertRedirect(route('login'));
        $this->actingAs($user->fresh())->withSession(['session_version' => 1])->get(route('dashboard'))->assertOk();
    }

    public function test_restoring_revokes_a_code_that_slipped_in_during_suspension(): void
    {
        $user = User::factory()->create();
        $page = Livewire::actingAs($this->admin())->test(Users::class)->call('suspend', $user->id);
        DB::table('oauth_auth_codes')->insert([
            'id' => Str::random(80), 'user_id' => $user->id, 'client_id' => (string) Str::uuid(),
            'revoked' => false, 'expires_at' => now()->addMinutes(10),
        ]);

        $page->call('restore', $user->id);

        $this->assertSame(0, DB::table('oauth_auth_codes')->where('revoked', false)->count());
    }

    public function test_jobs_that_record_their_own_failure_cannot_be_replayed(): void
    {
        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'failed_at' => now(),
            'payload' => json_encode(['displayName' => ExtractDocumentJob::class]), 'exception' => 'RuntimeException: x',
        ]);

        Livewire::actingAs($this->admin())->test(Health::class)
            ->assertDontSee('retryJob')
            ->call('retryJob', $uuid)
            ->assertForbidden();
    }

    public function test_sentry_redacts_wrapped_database_errors_and_inbound_headers(): void
    {
        $query = new QueryException('sqlite', 'select * from x where email = ?', ['secret@example.com'], new \Exception('boom'));
        $wrapper = new \RuntimeException($query->getMessage(), 0, $query);
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag($wrapper), new ExceptionDataBag($query)]);
        $event->setRequest(['headers' => ['X-Inbound-From' => ['secret@example.com'], 'Host' => ['app.test']]]);

        $event = SentryScrubber::beforeSend($event, EventHint::fromArray(['exception' => $wrapper]));

        foreach ($event->getExceptions() as $bag) {
            $this->assertStringNotContainsString('secret@example.com', $bag->getValue());
        }
        $this->assertSame(['Host' => ['app.test']], $event->getRequest()['headers']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function review(Organisation $org, string $line, array $attributes = []): LineReview
    {
        $review = new LineReview;
        $review->forceFill([
            'organisation_id' => $org->id, 'source_kind' => 'spend', 'parent_transaction_id' => 'p1', 'line_item_id' => $line,
            ...$attributes,
        ])->save();

        return $review;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function org(User $member): Organisation
    {
        $org = Organisation::create(['name' => 'Acme Ltd', 'slug' => 'acme', 'xero_tenant_id' => (string) Str::uuid()]);
        $org->users()->attach($member->id, ['role' => 'admin']);

        return $org;
    }

    private function failedRun(Organisation $org, string $status = SyncRun::STATUS_FAILED): SyncRun
    {
        return SyncRun::create(['organisation_id' => $org->id, 'status' => $status, 'started_at' => now()]);
    }
}
