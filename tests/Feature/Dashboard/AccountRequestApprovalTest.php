<?php

namespace Tests\Feature\Dashboard;

use App\Livewire\Dashboard\ManageAccountRequests;
use App\Models\AccountRequest;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AccountRequestApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_approval_sends_invitation_and_marks_handled(): void
    {
        Notification::fake();
        [$admin, $org] = $this->adminWithOrg();
        $req = $this->makeRequest();

        Livewire::actingAs($admin)
            ->test(ManageAccountRequests::class)
            ->assertSee('Jo Bloggs')
            ->call('approve', $req->id, (string) $org->id, 'reviewer')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('invitations', [
            'email' => 'jo@example.com', 'organisation_id' => $org->id, 'role' => 'reviewer', 'invited_by' => $admin->id,
        ]);
        $req->refresh();
        $this->assertNotNull($req->handled_at);
        $this->assertSame('approved', $req->decision);
        $this->assertSame($admin->id, $req->handled_by);
        Notification::assertSentOnDemand(InvitationNotification::class);
    }

    public function test_global_admin_can_approve_into_any_organisation(): void
    {
        Notification::fake();
        [$admin] = $this->adminWithOrg();
        $other = $this->org('other');
        $req = $this->makeRequest();

        Livewire::actingAs($admin)
            ->test(ManageAccountRequests::class)
            ->call('approve', $req->id, (string) $other->id, 'admin')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('invitations', ['organisation_id' => $other->id, 'role' => 'admin']);
    }

    public function test_org_admin_who_is_not_global_admin_cannot_act(): void
    {
        Notification::fake();
        [, $org] = $this->adminWithOrg();
        $reviewer = User::factory()->create();
        $org->users()->attach($reviewer->id, ['role' => 'admin']);
        $req = $this->makeRequest();

        Livewire::actingAs($reviewer)
            ->test(ManageAccountRequests::class)
            ->assertDontSee('Jo Bloggs')
            ->call('approve', $req->id, (string) $org->id, 'reviewer')
            ->assertForbidden();
        Livewire::actingAs($reviewer)
            ->test(ManageAccountRequests::class)
            ->call('decline', $req->id)
            ->assertForbidden();

        $this->assertNull($req->fresh()->handled_at);
    }

    public function test_handled_request_cannot_be_approved_again(): void
    {
        Notification::fake();
        [$admin, $org] = $this->adminWithOrg();
        $req = $this->makeRequest();

        $component = Livewire::actingAs($admin)->test(ManageAccountRequests::class);
        $component->call('approve', $req->id, (string) $org->id, 'reviewer');
        $component->call('approve', $req->id, (string) $org->id, 'reviewer')->assertHasErrors('requests');

        $this->assertSame(1, Invitation::count());
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 1);
    }

    public function test_existing_member_is_rejected_without_consuming_request(): void
    {
        Notification::fake();
        [$admin, $org] = $this->adminWithOrg();
        $member = User::factory()->create(['email' => 'jo@example.com']);
        $org->users()->attach($member->id, ['role' => 'reviewer']);
        $req = $this->makeRequest();

        Livewire::actingAs($admin)
            ->test(ManageAccountRequests::class)
            ->call('approve', $req->id, (string) $org->id, 'reviewer')
            ->assertHasErrors('requests');

        $this->assertNull($req->fresh()->handled_at);
    }

    public function test_decline_marks_handled_without_invitation(): void
    {
        Notification::fake();
        [$admin] = $this->adminWithOrg();
        $req = $this->makeRequest();

        Livewire::actingAs($admin)->test(ManageAccountRequests::class)->call('decline', $req->id);

        $this->assertSame('declined', $req->fresh()->decision);
        $this->assertSame(0, Invitation::count());
        Notification::assertNothingSent();
    }

    public function test_requests_card_is_on_the_admin_access_page_only(): void
    {
        [$admin] = $this->adminWithOrg();
        $this->makeRequest();

        $this->actingAs($admin)->get(route('admin.access'))->assertSee('Account requests');
        $this->actingAs($admin)->get(route('dashboard'))->assertDontSee('Account requests');

        $orgAdmin = User::factory()->create();
        Organisation::query()->first()->users()->attach($orgAdmin->id, ['role' => 'admin']);
        $this->actingAs($orgAdmin)->get(route('admin.access'))->assertForbidden();
    }

    private function makeRequest(): AccountRequest
    {
        return AccountRequest::create(['name' => 'Jo Bloggs', 'email' => 'jo@example.com']);
    }

    private function org(string $slug): Organisation
    {
        return Organisation::create(['name' => ucfirst($slug), 'slug' => $slug, 'xero_tenant_id' => (string) Str::uuid()]);
    }

    /** @return array{0: User, 1: Organisation} */
    private function adminWithOrg(): array
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $org = $this->org('acme');

        return [$admin, $org];
    }

    public function test_users_admin_command_grants_and_revokes(): void
    {
        $user = User::factory()->create(['email' => 'boss@example.com']);

        $this->artisan('users:admin', ['email' => 'BOSS@example.com'])->assertSuccessful();
        $this->assertTrue($user->fresh()->is_admin);

        $this->artisan('users:admin', ['email' => 'boss@example.com', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($user->fresh()->is_admin);

        $this->artisan('users:admin', ['email' => 'nobody@example.com'])->assertFailed();
    }

    public function test_a_request_can_be_approved_as_a_new_customer(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        Notification::fake();
        $req = $this->makeRequest();

        Livewire::actingAs($admin)
            ->test(ManageAccountRequests::class)
            ->assertSee('Jo Bloggs')
            ->assertSee('New customer')
            ->call('approve', $req->id, 'new', 'reviewer')
            ->assertHasNoErrors();

        $this->assertSame('approved', $req->fresh()->decision);
        $this->assertNull(Invitation::query()->sole()->organisation_id);
    }

    public function test_failed_invitation_email_reopens_request_for_retry(): void
    {
        [$admin, $org] = $this->adminWithOrg();
        $req = $this->makeRequest();
        Notification::shouldReceive('route')->andThrow(new \RuntimeException('smtp down'));

        Livewire::actingAs($admin)
            ->test(ManageAccountRequests::class)
            ->call('approve', $req->id, (string) $org->id, 'reviewer')
            ->assertHasErrors('requests');

        $this->assertSame(0, Invitation::count());
        $req->refresh();
        $this->assertNull($req->handled_at);
        $this->assertNull($req->decision);
        $this->assertNull($req->handled_by);
    }
}
