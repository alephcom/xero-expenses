<?php

namespace App\Livewire\Admin;

use App\Models\AdminAuditEntry;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\WithPagination;

class Users extends AdminPage
{
    use WithPagination;

    public string $search = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function suspend(int $id): void
    {
        $user = User::query()->whereNull('suspended_at')->findOrFail($id);

        // So admins cannot lock themselves, or each other, out. Revoke admin first with users:admin.
        abort_if($user->is_admin, 403);

        DB::transaction(function () use ($user): void {
            $user->forceFill(['suspended_at' => now(), 'remember_token' => Str::random(60)])->save();

            // Disconnects their AI assistants. Restoring the user does not bring these back.
            foreach ($user->tokens()->with('refreshToken')->get() as $token) {
                $token->refreshToken?->revoke();
                $token->revoke();
            }
        });

        AdminAuditEntry::record('user.suspended', "Suspended the user {$user->email}.");
        $this->successMessage = __(':name is suspended.', ['name' => $user->email]);
    }

    public function restore(int $id): void
    {
        $user = User::query()->whereNotNull('suspended_at')->findOrFail($id);
        $user->forceFill(['suspended_at' => null])->save();

        AdminAuditEntry::record('user.restored', "Restored the user {$user->email}.");
        $this->successMessage = __(':name is restored.', ['name' => $user->email]);
    }

    public function render(): View
    {
        $term = '%'.trim($this->search).'%';

        return view('livewire.admin.users', [
            'users' => User::query()
                ->when(trim($this->search) !== '', fn ($query) => $query
                    ->where(fn ($query) => $query->where('name', 'like', $term)->orWhere('email', 'like', $term)))
                ->with('organisations')
                ->latest('id')
                ->paginate(25),
        ]);
    }
}
