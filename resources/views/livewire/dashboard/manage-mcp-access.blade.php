<div>
    <header class="space-y-1">
        <h3 class="text-lg font-medium text-gray-900">{{ __('AI assistants') }}</h3>
        <p class="text-sm text-gray-600">
            {{ __('Choose what members can do from Claude. Expense data an assistant reads is sent to Anthropic, the company that runs it. Members connect with this address:') }}
        </p>
        <p><code class="select-all break-all rounded bg-gray-100 px-2 py-1 text-sm text-gray-800">{{ route('mcp') }}</code></p>
    </header>

    <x-assistant-plan-notice class="mt-4" />

    @if ($successMessage)
        <div class="mt-4 rounded-md bg-green-50 p-3 text-sm text-green-800" role="status">
            {{ $successMessage }}
        </div>
    @endif

    <ul class="mt-4 divide-y divide-gray-100 border border-gray-100 rounded-lg">
        @foreach ($organisations as $organisation)
            <li wire:key="mcp-access-{{ $organisation->id }}" class="px-4 py-3">
                <label for="mcp_access_{{ $organisation->id }}" class="font-medium text-gray-900">{{ $organisation->name }}</label>
                <select
                    id="mcp_access_{{ $organisation->id }}"
                    wire:change="setAccess({{ $organisation->id }}, $event.target.value)"
                    class="block mt-1 w-full sm:w-auto border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm"
                >
                    @foreach ($levels as $level)
                        <option value="{{ $level->value }}" @selected($organisation->mcp_access === $level)>{{ $level->label() }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-gray-500">{{ $organisation->mcp_access->description() }}</p>
            </li>
        @endforeach
    </ul>

    @if ($changes->isNotEmpty())
        <h4 class="mt-6 text-base font-medium text-gray-900">{{ __('Recent changes by AI assistants') }}</h4>
        <ul class="mt-2 divide-y divide-gray-100 text-sm">
            @foreach ($changes as $change)
                <li wire:key="mcp-change-{{ $change->id }}" class="py-2">
                    <span class="text-gray-900">{{ $change->summary }}</span>
                    <span class="text-gray-500">
                        {{ $organisations->find($change->organisation_id)?->name }},
                        {{ __(':user using :client', ['user' => $change->user?->name ?? __('Deleted user'), 'client' => $change->client_name ?? __('an unknown app')]) }},
                        {{ $change->created_at->diffForHumans() }}
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
</div>
