<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Dashboard') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <div class="rounded-md bg-green-50 p-4 text-sm text-green-800" role="status">
                    {{ session('status') }}
                </div>
            @endif

            <div class="bg-white shadow-sm sm:rounded-lg">
                <div class="p-6 space-y-4">
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div>
                            <h3 class="text-lg font-medium text-gray-900">{{ __('Xero organisations') }}</h3>
                            <p class="text-sm text-gray-600 mt-1">{{ __('Connect Xero to add organisations you can review.') }}</p>
                        </div>
                        @if ($canConnectXero ?? true)
                            <a href="{{ route('xero.redirect') }}" class="inline-flex items-center justify-center px-4 py-2 bg-gray-800 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700">
                                {{ __('Connect Xero') }}
                            </a>
                        @endif
                    </div>

                    @if ($organisations->isEmpty())
                        <p class="text-sm text-gray-500">{{ __('No organisations yet. Use Connect Xero to link your Xero tenant(s).') }}</p>
                    @else
                        <ul class="divide-y divide-gray-100 border border-gray-100 rounded-lg">
                            @foreach ($organisations as $organisation)
                                <li class="flex flex-col gap-3 px-4 py-3">
                                    <div class="min-w-0">
                                        <p class="font-medium text-gray-900">{{ $organisation->name }}</p>
                                        <p class="text-xs text-gray-500">
                                            {{ __('Your role') }}: {{ $organisation->pivot->role === 'admin' ? __('Admin') : __('Reviewer') }}
                                        </p>
                                        @if ($organisation->isSuspended())
                                            <p class="text-xs text-red-600 mt-1">{{ __('This organisation is suspended. Contact support for help.') }}</p>
                                        @elseif ($organisation->xeroConnection?->needsReauthorization())
                                            <p class="text-xs text-red-600 mt-1">
                                                {{ __('The Xero connection has expired. Reconnect Xero to resume syncing.') }}
                                                @can('manageXeroConnection', $organisation)
                                                    <a href="{{ route('xero.redirect') }}" class="underline font-medium">{{ __('Reconnect Xero') }}</a>
                                                @else
                                                    {{ __('Ask an organisation admin to reconnect.') }}
                                                @endcan
                                            </p>
                                        @elseif ($organisation->xeroConnection?->lacksAttachmentScope())
                                            <p class="text-xs text-amber-700 mt-1">
                                                {{ __('Xero needs a new permission before receipts can be attached.') }}
                                                @can('manageXeroConnection', $organisation)
                                                    <a href="{{ route('xero.redirect') }}" class="underline font-medium">{{ __('Reconnect Xero') }}</a>
                                                @else
                                                    {{ __('Ask an organisation admin to reconnect.') }}
                                                @endcan
                                            </p>
                                        @endif
                                        @if ($organisation->last_synced_at)
                                            <p class="text-xs text-gray-500 mt-1">{{ __('Last synced') }}: {{ $organisation->last_synced_at->timezone(config('app.timezone'))->toDayDateTimeString() }}</p>
                                        @endif
                                        @unless ($organisation->isSuspended())
                                            <x-organisation-expense-totals
                                                class="mt-2"
                                                :stats="$organisationExpenseTotals[$organisation->id] ?? []"
                                            />
                                        @endunless
                                    </div>
                                    @unless ($organisation->isSuspended())
                                    <div class="flex flex-col gap-2 sm:flex-row">
                                        <a
                                            href="{{ route('orgs.expenses', $organisation) }}"
                                            wire:navigate
                                            class="inline-flex shrink-0 items-center justify-center px-4 py-2 w-full text-center sm:w-auto bg-gray-800 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150"
                                        >
                                            {{ __('Review expenses') }}
                                        </a>
                                        <a
                                            href="{{ route('orgs.documents', $organisation) }}"
                                            wire:navigate
                                            class="inline-flex shrink-0 items-center justify-center px-4 py-2 w-full text-center sm:w-auto bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2 transition ease-in-out duration-150"
                                        >
                                            {{ __('Receipts') }}
                                        </a>
                                    </div>
                                    @endunless
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

            <div class="bg-white shadow-sm sm:rounded-lg">
                <div class="p-6">
                    <livewire:dashboard.manage-organisation-team />
                </div>
            </div>

            @if (config('mcp.enabled') && $organisations->contains(fn ($organisation) => $organisation->pivot->role === 'admin'))
                <div class="bg-white shadow-sm sm:rounded-lg">
                    <div class="p-6">
                        <livewire:dashboard.manage-mcp-access />
                    </div>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
