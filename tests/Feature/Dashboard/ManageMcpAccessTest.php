<?php

namespace Tests\Feature\Dashboard;

use App\Enums\McpAccess;
use App\Livewire\Dashboard\ManageMcpAccess;
use App\Models\McpAuditEntry;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ManageMcpAccessTest extends TestCase
{
    use RefreshDatabase;

    private function organisation(string $name, User $user, string $role): Organisation
    {
        $organisation = Organisation::create(['name' => $name, 'slug' => Str::slug($name), 'xero_tenant_id' => (string) Str::uuid()]);
        $organisation->users()->attach($user->id, ['role' => $role]);

        return $organisation;
    }

    public function test_new_organisations_start_off(): void
    {
        $organisation = $this->organisation('Acme', User::factory()->create(), 'admin');

        $this->assertSame(McpAccess::Off, $organisation->mcp_access);
        $this->assertSame(McpAccess::Off, $organisation->fresh()->mcp_access);
    }

    public function test_admin_changes_the_level_and_sees_recent_changes(): void
    {
        $admin = User::factory()->create();
        $organisation = $this->organisation('Acme', $admin, 'admin');
        $hidden = $this->organisation('Hidden', $admin, 'reviewer');
        foreach ([[$organisation, 'Visible change'], [$hidden, 'Secret change']] as [$org, $summary]) {
            McpAuditEntry::create([
                'organisation_id' => $org->id, 'user_id' => $admin->id, 'client_name' => 'Claude',
                'tool' => 'mark_lines_reviewed', 'summary' => $summary, 'details' => [],
            ]);
        }

        Livewire::actingAs($admin)->test(ManageMcpAccess::class)
            ->assertSee('Visible change')
            ->assertSee('Only use this with a Claude Team plan that is set not to train on your data.')
            ->assertDontSee('Secret change')
            ->assertDontSee('Hidden')
            ->call('setAccess', $organisation->id, 'read');

        $this->assertSame(McpAccess::Read, $organisation->fresh()->mcp_access);
    }

    public function test_reviewers_and_outsiders_cannot_change_the_level(): void
    {
        $organisation = $this->organisation('Acme', User::factory()->create(), 'admin');
        $reviewer = User::factory()->create();
        $organisation->users()->attach($reviewer->id, ['role' => 'reviewer']);

        foreach ([$reviewer, User::factory()->create()] as $user) {
            Livewire::actingAs($user)->test(ManageMcpAccess::class)
                ->call('setAccess', $organisation->id, 'xero')
                ->assertForbidden();
        }
        $this->assertSame(McpAccess::Off, $organisation->fresh()->mcp_access);
    }

    public function test_dashboard_shows_the_card_only_to_admins_and_when_enabled(): void
    {
        $admin = User::factory()->create();
        $reviewer = User::factory()->create();
        $this->organisation('Acme', $admin, 'admin')->users()->attach($reviewer->id, ['role' => 'reviewer']);

        $this->actingAs($admin)->get('/dashboard')->assertSeeLivewire(ManageMcpAccess::class);
        $this->actingAs($reviewer)->get('/dashboard')->assertDontSeeLivewire(ManageMcpAccess::class);
        config(['mcp.enabled' => false]);
        $this->actingAs($admin)->get('/dashboard')->assertDontSeeLivewire(ManageMcpAccess::class);
        $this->get('/profile')->assertOk()->assertDontSee('Connected AI assistants');
    }
}
