<x-admin-page :title="__('Users')" :success="$successMessage">
    <x-admin-card>
        <x-text-input type="search" wire:model.live.debounce.300ms="search" class="w-full sm:w-72" :placeholder="__('Search by name or email')" :aria-label="__('Search by name or email')" />

        <ul class="divide-y divide-gray-100">
            @forelse ($users as $user)
                <li wire:key="user-{{ $user->id }}" class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 py-3 text-sm">
                    <div class="min-w-0">
                        <p class="font-medium text-gray-900 break-words">
                            {{ $user->name }} <span class="font-normal text-gray-600">&lt;{{ $user->email }}&gt;</span>
                            @if ($user->is_admin)
                                <span class="ml-1 rounded bg-indigo-100 px-1.5 py-0.5 text-xs text-indigo-800">{{ __('Global admin') }}</span>
                            @endif
                            @if ($user->isSuspended())
                                <span class="ml-1 rounded bg-red-100 px-1.5 py-0.5 text-xs text-red-800">{{ __('Suspended') }}</span>
                            @endif
                        </p>
                        <p class="text-gray-600">
                            {{ $user->organisations->map(fn ($org) => $org->name.' ('.$org->pivot->role.')')->implode(', ') ?: __('No organisations') }}
                        </p>
                        <p class="text-gray-500">
                            {{ __('Signed up :date', ['date' => $user->created_at->toFormattedDateString()]) }} ·
                            {{ $user->last_login_at ? __('last signed in :when', ['when' => $user->last_login_at->diffForHumans()]) : __('no sign-in recorded') }}
                        </p>
                    </div>
                    @if ($user->isSuspended())
                        <x-secondary-button wire:click="restore({{ $user->id }})">{{ __('Restore') }}</x-secondary-button>
                    @elseif (! $user->is_admin)
                        <x-secondary-button wire:click="suspend({{ $user->id }})" wire:confirm="{{ __('Suspend :name? They are signed out and their AI assistants are disconnected.', ['name' => $user->email]) }}">{{ __('Suspend') }}</x-secondary-button>
                    @endif
                </li>
            @empty
                <li class="py-3 text-sm text-gray-500">{{ __('No users found.') }}</li>
            @endforelse
        </ul>

        {{ $users->links() }}
    </x-admin-card>
</x-admin-page>
