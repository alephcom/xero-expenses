<x-admin-page :title="__('Activity')">
    <x-admin-card>
        <ul class="divide-y divide-gray-100 text-sm">
            @forelse ($entries as $entry)
                <li class="py-2">
                    <p class="text-gray-900 break-words">{{ $entry->summary }}</p>
                    <p class="text-gray-500">{{ $entry->user?->email ?? __('Deleted user') }} · {{ $entry->created_at->toDayDateTimeString() }}</p>
                </li>
            @empty
                <li class="text-gray-500">{{ __('Nothing yet.') }}</li>
            @endforelse
        </ul>

        {{ $entries->links() }}
    </x-admin-card>
</x-admin-page>
