<?php

namespace App\Livewire\Admin;

use App\Models\AdminAuditEntry;
use App\Models\Organisation;
use App\Models\SyncRun;
use Illuminate\Contracts\View\View;
use Livewire\WithPagination;

class Organisations extends AdminPage
{
    use WithPagination;

    public string $search = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function suspend(int $id): void
    {
        $organisation = Organisation::query()->whereNull('suspended_at')->findOrFail($id);
        $organisation->forceFill(['suspended_at' => now()])->save();

        AdminAuditEntry::record('organisation.suspended', "Suspended the organisation {$organisation->name}.");
        $this->successMessage = __(':name is suspended.', ['name' => $organisation->name]);
    }

    public function restore(int $id): void
    {
        $organisation = Organisation::query()->whereNotNull('suspended_at')->findOrFail($id);
        $organisation->forceFill(['suspended_at' => null])->save();

        AdminAuditEntry::record('organisation.restored', "Restored the organisation {$organisation->name}.");
        $this->successMessage = __(':name is restored.', ['name' => $organisation->name]);
    }

    public function render(): View
    {
        $organisations = Organisation::query()
            ->when(trim($this->search) !== '', fn ($query) => $query->where('name', 'like', '%'.trim($this->search).'%'))
            ->with('xeroConnection')
            ->withCount('users')
            ->orderBy('name')
            ->paginate(25);

        return view('livewire.admin.organisations', [
            'organisations' => $organisations,
            'latestSyncs' => SyncRun::withoutGlobalScopes()
                ->whereIn('id', SyncRun::withoutGlobalScopes()
                    ->selectRaw('MAX(id)')
                    ->whereIn('organisation_id', $organisations->getCollection()->modelKeys())
                    ->groupBy('organisation_id'))
                ->get()
                ->keyBy('organisation_id'),
        ]);
    }
}
