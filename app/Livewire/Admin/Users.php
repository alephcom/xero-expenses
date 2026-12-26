<?php

namespace App\Livewire\Admin;

use App\Jobs\SyncXeroReviewerAccessJob;
use App\Models\AdminAuditEntry;
use App\Models\User;
use App\Support\AssistantConnectionLock;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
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

        // Holding the clients' rows stops a token request already under way from storing new tokens
        // after these are revoked.
        $clientIds = $user->tokens()->pluck('client_id')
            ->merge(Passport::authCode()->newQuery()->where('user_id', $user->id)->pluck('client_id'))
            ->map(fn (mixed $id): string => (string) $id)
            ->unique()->values()->all();

        AssistantConnectionLock::hold($clientIds, function () use ($user): void {
            $user->forceFill([
                'suspended_at' => now(),
                'remember_token' => Str::random(60),
                // Signs out every session, including ones idle until after a restore.
                'session_version' => $user->session_version + 1,
            ])->save();

            $this->disconnectAssistants($user);
        });

        AdminAuditEntry::record('user.suspended', "Suspended the user {$user->email}.");
        $this->successMessage = __(':name is suspended.', ['name' => $user->email]);
    }

    public function restore(int $id): void
    {
        $user = User::query()->whereNotNull('suspended_at')->findOrFail($id);
        DB::transaction(function () use ($user): void {
            // Again: an approval already under way when they were suspended can have added a code since.
            $this->disconnectAssistants($user);
            $user->forceFill(['suspended_at' => null])->save();
        });
        // Their Xero-granted access may have changed while rechecks were skipped.
        SyncXeroReviewerAccessJob::dispatch($user->id);

        AdminAuditEntry::record('user.restored', "Restored the user {$user->email}.");
        $this->successMessage = __(':name is restored.', ['name' => $user->email]);
    }

    /** Restoring a user does not bring these back. */
    private function disconnectAssistants(User $user): void
    {
        $tokenIds = $user->tokens()->pluck('id');
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
        Passport::token()->newQuery()->whereKey($tokenIds)->update(['revoked' => true]);
        Passport::authCode()->newQuery()->where('user_id', $user->id)->update(['revoked' => true]);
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
