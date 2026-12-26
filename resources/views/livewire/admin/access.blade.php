<x-admin-page :title="__('Access')" :success="$successMessage">
    <x-admin-card :title="__('Open sign-up')">
        <p class="text-sm text-gray-600">
            {{ $openSignup ? __('On: anyone with a Xero login can create an account and connect their organisation.') : __('Off: new accounts need an invitation.') }}
        </p>
        @if ($openSignup)
            <x-secondary-button wire:click="setOpenSignup(false)">{{ __('Turn off') }}</x-secondary-button>
        @else
            <x-primary-button type="button" wire:click="setOpenSignup(true)" wire:confirm="{{ __('Let anyone with a Xero login create an account?') }}">{{ __('Turn on') }}</x-primary-button>
        @endif
    </x-admin-card>

    <x-admin-card :title="__('Invite someone')">
        <form wire:submit="invite" class="flex flex-col sm:flex-row sm:flex-wrap gap-2" x-data="{ target: $wire.entangle('target') }">
            <x-text-input type="email" wire:model="email" required class="sm:w-72" :placeholder="__('Email address')" :aria-label="__('Email address')" />
            <select x-model="target" class="border-gray-300 rounded-md shadow-sm text-sm" aria-label="{{ __('Organisation') }}">
                <option value="new">{{ __('New customer (own organisation)') }}</option>
                @foreach ($organisations as $organisation)
                    <option value="{{ $organisation->id }}">{{ $organisation->name }}</option>
                @endforeach
            </select>
            <select wire:model="role" x-show="target !== 'new'" class="border-gray-300 rounded-md shadow-sm text-sm" aria-label="{{ __('Access level') }}">
                <option value="reviewer">{{ __('Reviewer') }}</option>
                <option value="admin">{{ __('Admin') }}</option>
            </select>
            <x-primary-button>{{ __('Send invitation') }}</x-primary-button>
        </form>
        <x-input-error :messages="array_merge($errors->get('email'), $errors->get('target'))" />

        @if ($invitations->isNotEmpty())
            <h4 class="text-sm font-medium text-gray-900">{{ __('New customers not yet accepted') }}</h4>
            <ul class="divide-y divide-gray-100">
                @foreach ($invitations as $invitation)
                    <li wire:key="invitation-{{ $invitation->id }}" class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 py-2 text-sm">
                        <span class="text-gray-700 break-words">
                            {{ $invitation->email }} ·
                            {{ $invitation->isValid() ? __('expires :when', ['when' => $invitation->expires_at->diffForHumans()]) : __('expired') }}
                        </span>
                        <span class="flex gap-2">
                            <x-secondary-button wire:click="resend({{ $invitation->id }})">{{ __('Resend') }}</x-secondary-button>
                            <x-secondary-button wire:click="revoke({{ $invitation->id }})" wire:confirm="{{ __('Revoke this invitation?') }}">{{ __('Revoke') }}</x-secondary-button>
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-admin-card>

    <x-admin-card>
        <livewire:dashboard.manage-account-requests />
    </x-admin-card>
</x-admin-page>
