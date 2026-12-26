<x-admin-page :title="__('Organisations')" :success="$successMessage">
    <x-admin-card>
        <x-text-input type="search" wire:model.live.debounce.300ms="search" class="w-full sm:w-72" :placeholder="__('Search by name')" :aria-label="__('Search by name')" />

        <ul class="divide-y divide-gray-100">
            @forelse ($organisations as $organisation)
                @php($run = $latestSyncs->get($organisation->id))
                <li wire:key="org-{{ $organisation->id }}" class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 py-3 text-sm">
                    <div class="min-w-0">
                        <p class="font-medium text-gray-900">
                            {{ $organisation->name }}
                            @if ($organisation->isSuspended())
                                <span class="ml-1 rounded bg-red-100 px-1.5 py-0.5 text-xs text-red-800">{{ __('Suspended') }}</span>
                            @endif
                        </p>
                        <p class="text-gray-600">
                            {{ trans_choice(':count user|:count users', $organisation->users_count) }} ·
                            {{ __('Joined :date', ['date' => $organisation->created_at->toFormattedDateString()]) }} ·
                            @if ($organisation->xeroConnection === null)
                                {{ __('Xero not connected') }}
                            @elseif ($organisation->xeroConnection->needsReauthorization())
                                <span class="text-red-600">{{ __('Xero needs reconnecting') }}</span>
                            @else
                                {{ __('Xero connected') }}
                            @endif
                        </p>
                        <p class="text-gray-500">
                            @if ($run)
                                {{ __('Latest sync: :status, :when', ['status' => $run->status, 'when' => $run->updated_at->diffForHumans()]) }}
                            @else
                                {{ __('Never synced') }}
                            @endif
                        </p>
                    </div>
                    @if ($organisation->isSuspended())
                        <x-secondary-button wire:click="restore({{ $organisation->id }})">{{ __('Restore') }}</x-secondary-button>
                    @else
                        <x-secondary-button wire:click="suspend({{ $organisation->id }})" wire:confirm="{{ __('Suspend :name? Its members lose access until you restore it.', ['name' => $organisation->name]) }}">{{ __('Suspend') }}</x-secondary-button>
                    @endif
                </li>
            @empty
                <li class="py-3 text-sm text-gray-500">{{ __('No organisations found.') }}</li>
            @endforelse
        </ul>

        {{ $organisations->links() }}
    </x-admin-card>
</x-admin-page>
