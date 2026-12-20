<div>
    @if ($allowed)
        <header class="space-y-1">
            <h3 class="text-lg font-medium text-gray-900">{{ __('Account requests') }}</h3>
            <p class="text-sm text-gray-600">
                {{ __('People who asked for access from the public form. Approving sends an invitation email for the organisation you choose; they must sign in with Xero using that address.') }}
            </p>
        </header>

        @if ($successMessage)
            <div class="mt-4 rounded-md bg-green-50 p-3 text-sm text-green-800" role="status">
                {{ $successMessage }}
            </div>
        @endif

        <x-input-error :messages="$errors->get('requests')" class="mt-4" />

        @if ($organisations->isEmpty() && $requests->isNotEmpty())
            <p class="mt-4 text-sm text-gray-500">{{ __('Connect an organisation before approving; requests are approved into an organisation. You can still decline.') }}</p>
        @endif

        @if ($requests->isEmpty())
            <p class="mt-4 text-sm text-gray-500">{{ __('No pending requests.') }}</p>
        @else
            <ul class="mt-4 divide-y divide-gray-100 border border-gray-100 rounded-lg">
                @foreach ($requests as $accountRequest)
                    <li
                        wire:key="account-request-{{ $accountRequest->id }}"
                        x-data="{ org: '{{ $organisations->first()?->id }}', role: 'reviewer' }"
                        class="flex flex-col gap-3 px-4 py-3"
                    >
                        <div class="min-w-0 text-sm">
                            <p class="font-medium text-gray-900">
                                {{ $accountRequest->name }}
                                <span class="font-normal text-gray-600">&lt;{{ $accountRequest->email }}&gt;</span>
                            </p>
                            @if ($accountRequest->company)
                                <p class="text-gray-600">{{ $accountRequest->company }}</p>
                            @endif
                            @if ($accountRequest->message)
                                <p class="mt-1 whitespace-pre-line text-gray-700">{{ $accountRequest->message }}</p>
                            @endif
                            <p class="mt-1 text-xs text-gray-500">{{ $accountRequest->created_at->diffForHumans() }}</p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            @if ($organisations->isNotEmpty())
                            <select x-model="org" class="border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm" aria-label="{{ __('Organisation') }}">
                                @foreach ($organisations as $org)
                                    <option value="{{ $org->id }}">{{ $org->name }}</option>
                                @endforeach
                            </select>
                            <select x-model="role" class="border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm" aria-label="{{ __('Access level') }}">
                                <option value="reviewer">{{ __('Reviewer') }}</option>
                                <option value="admin">{{ __('Admin') }}</option>
                            </select>
                            <x-primary-button type="button" x-on:click="$wire.approve({{ $accountRequest->id }}, org, role)">
                                {{ __('Approve & invite') }}
                            </x-primary-button>
                            @endif
                            <x-secondary-button
                                type="button"
                                wire:click="decline({{ $accountRequest->id }})"
                                wire:confirm="{{ __('Decline this request?') }}"
                            >
                                {{ __('Decline') }}
                            </x-secondary-button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</div>
