<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900">{{ __('Connected AI assistants') }}</h2>
        <p class="mt-1 text-sm text-gray-600">
            {{ __('These can use this app as you, within the limits each organisation’s admins set.') }}
        </p>
    </header>

    <x-assistant-plan-notice class="mt-4" />

    @if ($connections->isEmpty())
        <p class="mt-4 text-sm text-gray-500">{{ __('None connected. To add one, give your assistant this address:') }}</p>
        <p class="mt-2"><code class="select-all break-all rounded bg-gray-100 px-2 py-1 text-sm text-gray-800">{{ route('mcp') }}</code></p>
    @else
        <ul class="mt-4 divide-y divide-gray-100 border border-gray-100 rounded-lg">
            @foreach ($connections as $clientId => $connection)
                <li wire:key="assistant-{{ $clientId }}" class="flex items-center justify-between gap-3 px-4 py-3">
                    <div class="min-w-0 text-sm">
                        <p class="font-medium text-gray-900">{{ $connection['client']->name }}</p>
                        <p class="text-gray-500">{{ __('Last active') }} {{ $connection['last_renewed_at']->diffForHumans() }}</p>
                    </div>
                    <x-secondary-button type="button" wire:click="disconnect('{{ $clientId }}')" wire:confirm="{{ __('Disconnect this assistant?') }}">
                        {{ __('Disconnect') }}
                    </x-secondary-button>
                </li>
            @endforeach
        </ul>
    @endif
</section>
