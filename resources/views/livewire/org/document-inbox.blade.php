<div>
    <header class="bg-white shadow">
        <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8 flex flex-col gap-4 sm:flex-row sm:justify-between sm:items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Documents') }} — {{ $organisation->name }}</h2>
            <a href="{{ route('dashboard') }}" wire:navigate class="inline-flex justify-center items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50">
                {{ __('Dashboard') }}
            </a>
        </div>
    </header>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <form wire:submit="save" class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 space-y-3">
                <x-input-label for="files" :value="__('Upload receipts and invoices')" />
                <input id="files" type="file" wire:model="files" multiple accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.heic,.heif" class="block w-full text-sm text-gray-700">
                <p class="text-xs text-gray-500">{{ __('PDF or image, up to 25 MB each, :max at a time.', ['max' => \App\Livewire\Org\DocumentInbox::MAX_FILES]) }}</p>
                <x-input-error :messages="$errors->get('files')" />
                <x-input-error :messages="\Illuminate\Support\Arr::flatten($errors->get('files.*'))" />
                <x-primary-button wire:loading.attr="disabled" wire:target="files, save">{{ __('Upload') }}</x-primary-button>
                <p wire:loading wire:target="files, save" class="text-sm text-gray-500" role="status">{{ __('Uploading…') }}</p>
            </form>

            @if ($forwardTo || auth()->user()->can('manageInboundEmail', $organisation))
                <div class="bg-white shadow-sm sm:rounded-lg p-4 text-sm text-gray-700 space-y-1">
                    @if ($forwardTo)
                        <p>{{ __('Or forward receipts to') }} <span class="font-mono break-all select-all">{{ $forwardTo }}</span></p>
                    @endif
                    @can('manageInboundEmail', $organisation)
                        <p>
                            <a class="underline" href="{{ route('orgs.email', $organisation) }}" wire:navigate>{{ __('Email settings') }}</a>
                            @if ($emailAttention)
                                <span class="font-semibold text-amber-700">· {{ trans_choice(':count message needs attention|:count messages need attention', $emailAttention) }}</span>
                            @endif
                        </p>
                    @endcan
                </div>
            @endif

            @if ($results)
                <ul class="bg-white shadow-sm sm:rounded-lg divide-y divide-gray-100" role="status">
                    @foreach ($results as $result)
                        <li class="px-4 py-3 text-sm">
                            <span class="font-medium break-all">{{ $result['name'] }}</span>:
                            <span @class(['text-green-700' => $result['outcome'] === 'stored', 'text-amber-700' => $result['outcome'] === 'duplicate', 'text-red-700' => $result['outcome'] === 'failed'])>{{ $result['message'] }}</span>
                            @if ($result['id'])
                                <a class="underline" href="{{ route('orgs.documents.show', [$organisation, $result['id']]) }}" wire:navigate>{{ __('View') }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            @if ($matchingDataStale)
                <p class="rounded-md bg-amber-50 p-4 text-sm text-amber-900">{{ __('The last sync could not update the Xero data used for matching receipts. Run a sync again.') }}</p>
            @endif

            @unless ($canRead)
                <p class="rounded-md bg-amber-50 p-4 text-sm text-amber-900">{{ __('Documents are stored but not read: ANTHROPIC_API_KEY is not set.') }}</p>
            @endunless

            @if ($documents->contains(fn ($d) => in_array($d->status, \App\Models\Document::PENDING_STATUSES, true)))
                <span class="sr-only" wire:poll.3s aria-hidden="true">{{ __('Reading status polling') }}</span>
            @endif

            <div class="bg-white shadow-sm sm:rounded-lg">
                @if ($documents->isEmpty())
                    <p class="p-6 text-sm text-gray-500">{{ __('No documents yet.') }}</p>
                @else
                    <ul class="divide-y divide-gray-100">
                        @foreach ($documents as $document)
                            <li wire:key="document-{{ $document->id }}">
                                <a href="{{ route('orgs.documents.show', [$organisation, $document->public_id]) }}" wire:navigate class="block px-4 py-3 hover:bg-gray-50">
                                    <p class="font-medium text-gray-900 break-all">{{ $document->original_filename }}</p>
                                    @if ($document->supplier_name || $document->total !== null)
                                        <p class="text-sm text-gray-700 break-all">{{ $document->supplier_name }} @if ($document->total !== null) · {{ \App\Services\Documents\DocumentFields::display($document->total) }} {{ $document->currency_code }} @endif</p>
                                    @endif
                                    <p class="text-xs text-gray-500">
                                        <span @class(['font-semibold', 'text-red-700' => $document->status === 'failed', 'text-amber-700' => $document->status === 'needs_review', 'text-green-700' => $document->status === 'ready'])>{{ $document->statusLabel() }}</span> ·
                                        {{ $document->created_at->timezone(config('app.timezone'))->toDayDateTimeString() }}
                                        · {{ \Illuminate\Support\Number::fileSize($document->size, precision: 1) }}
                                        @if ($document->publication?->status === 'done') · <span class="text-green-800">{{ __('Attached to Xero') }}</span>
                                        @elseif ($document->publication?->status === 'failed') · <span class="text-red-700">{{ __('Attaching failed') }}</span>
                                        @endif
                                        @if ($document->uploader) · {{ $document->uploader->name }} @endif
                                    </p>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    <div class="p-4">{{ $documents->links() }}</div>
                @endif
            </div>
        </div>
    </div>
</div>
