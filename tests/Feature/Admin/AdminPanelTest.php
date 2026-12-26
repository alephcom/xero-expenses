<?php

namespace Tests\Feature\Admin;

use App\Jobs\ProcessInboundEmailJob;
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
use App\Models\Organisation;
use App\Models\SyncRun;
use App\Models\User;
use App\Support\SentryScrubber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Sentry\Event;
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
