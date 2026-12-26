@props(['organisation', 'tab', 'unmatched' => 0, 'syncing' => false])

<header class="bg-white shadow">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-5">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="min-w-0">
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ $organisation->name }}</h2>
                @if ($organisation->last_synced_at)
                    <p class="text-xs text-gray-500">{{ __('Last synced') }} {{ $organisation->last_synced_at->diffForHumans() }}</p>
                @else
                    <p class="text-xs text-amber-700">{{ __('Not synced yet. Run a sync to load data.') }}</p>
                @endif
            </div>
            <div class="flex flex-wrap gap-2">
                <x-secondary-button type="button" wire:click="requestSync" wire:loading.attr="disabled" wire:target="requestSync" :disabled="$syncing">
                    {{ __('Refresh from Xero') }}
                </x-secondary-button>
                @can('manageDocuments', $organisation)
                    <label class="inline-flex cursor-pointer items-center px-4 py-2 bg-gray-800 rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700 focus-within:ring-2 focus-within:ring-indigo-500">
                        <span wire:loading.remove wire:target="files, save">{{ __('Upload receipts') }}</span>
                        <span wire:loading wire:target="files, save" role="status">{{ __('Uploading…') }}</span>
                        <input type="file" class="sr-only" wire:model="files" x-on:livewire-upload-finish="$wire.save()" multiple accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.heic,.heif">
                    </label>
                @endcan
            </div>
        </div>
        <nav class="mt-4 flex gap-6 text-sm font-medium" aria-label="{{ __('Workspace') }}">
            @foreach (['expenses' => [__('Expenses'), route('orgs.expenses', $organisation)], 'receipts' => [__('Unmatched receipts'), route('orgs.documents', $organisation)]] as $key => [$label, $url])
                <a href="{{ $url }}" wire:navigate @if ($tab === $key) aria-current="page" @endif
                    @class(['border-b-2 pb-3', 'border-indigo-500 text-gray-900' => $tab === $key, 'border-transparent text-gray-500 hover:text-gray-700' => $tab !== $key])>
                    {{ $label }}
                    @if ($key === 'receipts' && $unmatched > 0)
                        <span class="ml-1 rounded-full bg-amber-100 px-2 text-xs text-amber-900">{{ $unmatched }}</span>
                    @endif
                </a>
            @endforeach
        </nav>
    </div>
</header>
