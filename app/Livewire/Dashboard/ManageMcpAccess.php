<?php

namespace App\Livewire\Dashboard;

use App\Enums\McpAccess;
use App\Enums\OrganisationRole;
use App\Models\McpAuditEntry;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Lets organisation admins choose what AI assistants may do, and see what they changed.
 */
class ManageMcpAccess extends Component
{
    use AuthorizesRequests;

    private const RECENT_CHANGES = 20;

    public ?string $successMessage = null;

    public function render(): View
    {
        $organisations = $this->adminOrganisations();

        return view('livewire.dashboard.manage-mcp-access', [
            'organisations' => $organisations,
            'levels' => McpAccess::cases(),
            'changes' => McpAuditEntry::withoutGlobalScopes()
                ->whereIn('organisation_id', $organisations->modelKeys())
                ->with('user')
                ->latest('id')
                ->limit(self::RECENT_CHANGES)
                ->get(),
        ]);
    }

    public function setAccess(int $organisationId, string $level): void
    {
        $access = McpAccess::tryFrom($level);
        $organisation = Organisation::query()->find($organisationId);
        if ($access === null || $organisation === null) {
            return;
        }

        $this->authorize('manageMcpAccess', $organisation);

        $organisation->mcp_access = $access;
        $organisation->save();

        $this->successMessage = __('AI assistant access for :org is now: :level.', [
            'org' => $organisation->name,
            'level' => $access->label(),
        ]);
    }

    /**
     * @return Collection<int, Organisation>
     */
    private function adminOrganisations(): Collection
    {
        /** @var User $user */
        $user = auth()->user();

        return $user->organisations()
            ->wherePivot('role', OrganisationRole::Admin->value)
            ->whereNull('organisations.suspended_at')
            ->orderBy('name')
            ->get();
    }
}
