<?php

namespace App\Livewire\Admin;

use App\Models\AdminAuditEntry;
use App\Models\AppSetting;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

class Access extends AdminPage
{
    public string $email = '';

    /** "new" for a new customer, otherwise an organisation id. */
    public string $target = 'new';

    public string $role = 'reviewer';

    public function setOpenSignup(bool $open): void
    {
        $this->resetMessages();
        AppSetting::setOpenSignup($open);

        AdminAuditEntry::record('signup.'.($open ? 'opened' : 'closed'), $open ? 'Turned open sign-up on.' : 'Turned open sign-up off.');
        $this->successMessage = $open ? __('Open sign-up is on.') : __('Open sign-up is off.');
    }

    public function invite(): void
    {
        $this->resetMessages();
        $this->email = mb_strtolower(trim($this->email));
        $this->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => [Rule::in(['admin', 'reviewer'])],
        ]);

        $organisation = null;
        if ($this->target !== 'new') {
            $organisation = Organisation::query()->whereNull('suspended_at')->find((int) $this->target);
            if ($organisation === null) {
                $this->addError('target', __('Choose an organisation.'));

                return;
            }
        }

        $existing = User::query()->whereRaw('LOWER(email) = ?', [$this->email]);
        if ($organisation === null ? $existing->exists() : $organisation->users()->whereRaw('LOWER(users.email) = ?', [$this->email])->exists()) {
            $this->addError('email', __('That person already has this access.'));

            return;
        }

        /** @var User $admin */
        $admin = auth()->user();
        $plain = Invitation::issue($organisation, $this->email, $this->role, $admin);

        if (! $this->send($this->email, $plain)) {
            return;
        }

        AdminAuditEntry::record('invitation.sent', "Invited {$this->email} (".($organisation?->name ?? 'new customer').').');
        $this->successMessage = __('Invitation sent to :email.', ['email' => $this->email]);
        $this->reset('email');
    }

    /** Only new-customer invitations: organisation admins manage their own. */
    public function resend(int $id): void
    {
        $this->resetMessages();
        $invitation = $this->newCustomerInvitation($id);
        /** @var User $admin */
        $admin = auth()->user();

        if (! $this->send($invitation->email, $invitation->regenerateTokenForResend($admin))) {
            return;
        }

        AdminAuditEntry::record('invitation.resent', "Resent the invitation to {$invitation->email}.");
        $this->successMessage = __('Invitation sent to :email.', ['email' => $invitation->email]);
    }

    public function revoke(int $id): void
    {
        $this->resetMessages();
        $invitation = $this->newCustomerInvitation($id);
        $invitation->delete();

        AdminAuditEntry::record('invitation.revoked', "Revoked the invitation for {$invitation->email}.");
        $this->successMessage = __('Invitation revoked.');
    }

    public function render(): View
    {
        return view('livewire.admin.access', [
            'openSignup' => AppSetting::openSignup(),
            'organisations' => Organisation::query()->whereNull('suspended_at')->orderBy('name')->get(),
            'invitations' => Invitation::query()->whereNull('organisation_id')->whereNull('accepted_at')->latest('id')->get(),
        ]);
    }

    private function resetMessages(): void
    {
        $this->successMessage = null;
        $this->resetErrorBag();
    }

    private function newCustomerInvitation(int $id): Invitation
    {
        return Invitation::query()->whereNull('organisation_id')->whereNull('accepted_at')->findOrFail($id);
    }

    private function send(string $email, string $plain): bool
    {
        try {
            Notification::route('mail', $email)->notify(new InvitationNotification($plain));

            return true;
        } catch (\Throwable $e) {
            report($e);
            $this->addError('email', __('The invitation email failed to send. Use Resend to try again.'));

            return false;
        }
    }
}
