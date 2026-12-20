<?php

namespace App\Livewire\Dashboard;

use App\Models\AccountRequest;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;
use Livewire\Component;

/**
 * Pending public account requests, for global admins. Approving one sends the normal
 * invitation email for the organisation the admin chooses.
 */
class ManageAccountRequests extends Component
{
    use AuthorizesRequests;

    public ?string $successMessage = null;

    public function render(): View
    {
        $allowed = Gate::allows('review-account-requests');

        return view('livewire.dashboard.manage-account-requests', [
            'allowed' => $allowed,
            'organisations' => $allowed ? Organisation::query()->orderBy('name')->get() : collect(),
            'requests' => $allowed ? AccountRequest::query()->pending()->oldest()->get() : collect(),
        ]);
    }

    public function approve(int $requestId, string $organisationId, string $role): void
    {
        $this->authorize('review-account-requests');

        if (! in_array($role, ['admin', 'reviewer'], true)) {
            return;
        }

        $organisation = Organisation::query()->find((int) $organisationId);
        if ($organisation === null) {
            $this->addError('requests', __('Choose an organisation.'));

            return;
        }

        $accountRequest = AccountRequest::query()->pending()->find($requestId);
        if ($accountRequest === null) {
            $this->addError('requests', __('That request was already handled.'));

            return;
        }

        $already = $organisation->users()
            ->whereRaw('LOWER(users.email) = ?', [strtolower($accountRequest->email)])
            ->exists();
        if ($already) {
            $this->addError('requests', __(':email is already a member of :org.', [
                'email' => $accountRequest->email,
                'org' => $organisation->name,
            ]));

            return;
        }

        /** @var User $user */
        $user = auth()->user();

        // Closing the request and creating the invitation succeed or fail together.
        $plain = DB::transaction(function () use ($accountRequest, $organisation, $role, $user): ?string {
            if (! $accountRequest->markHandled('approved', $user)) {
                return null;
            }

            return Invitation::issue($organisation, $accountRequest->email, $role, $user);
        });

        if ($plain === null) {
            $this->addError('requests', __('That request was already handled.'));

            return;
        }

        try {
            Notification::route('mail', $accountRequest->email)
                ->notify(new InvitationNotification($plain));
        } catch (\Throwable $e) {
            report($e);

            // Undo the approval so it can simply be retried from this card.
            DB::transaction(function () use ($accountRequest, $plain): void {
                Invitation::query()->where('token_hash', Invitation::hashToken($plain))->delete();
                AccountRequest::query()->whereKey($accountRequest->id)
                    ->update(['handled_at' => null, 'decision' => null, 'handled_by' => null]);
            });

            $this->addError('requests', __('The invitation email failed to send, so the request is still pending. Please try again.'));

            return;
        }

        $this->successMessage = __('Invitation sent to :email.', ['email' => $accountRequest->email]);
    }

    public function decline(int $requestId): void
    {
        $this->authorize('review-account-requests');

        $accountRequest = AccountRequest::query()->pending()->find($requestId);
        if ($accountRequest === null) {
            $this->addError('requests', __('That request was already handled.'));

            return;
        }

        /** @var User $user */
        $user = auth()->user();

        if ($accountRequest->markHandled('declined', $user)) {
            $this->successMessage = __('Request declined.');
        }
    }
}
