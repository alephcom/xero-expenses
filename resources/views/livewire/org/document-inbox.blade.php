<div>
    <x-workspace-header :organisation="$organisation" tab="receipts" :unmatched="$unmatchedCount" :syncing="$activeSyncRunId !== null" />

    <div class="py-6">
        @if ($activeSyncRunId)
            <span class="sr-only" wire:poll.2s="pollSyncStatus" aria-hidden="true">{{ __('Sync status polling') }}</span>
        @endif
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex gap-4 items-start">
            <div class="min-w-0 flex-1 space-y-4">
                @foreach (['status' => 'bg-green-50 text-green-800', 'sync_status_warning' => 'bg-amber-50 text-amber-900', 'sync_error' => 'bg-red-50 text-red-800'] as $flash => $colour)
                    @if (session($flash))
                        <div class="rounded-md p-4 text-sm {{ $colour }}" role="{{ $flash === 'sync_error' ? 'alert' : 'status' }}">{{ session($flash) }}</div>
                    @endif
                @endforeach

                <x-upload-results :organisation="$organisation" :results="$results" :errors="$errors" />

                @if ($matchingDataStale)
                    <p class="rounded-md bg-amber-50 p-4 text-sm text-amber-900">{{ __('The last sync could not update the Xero data used for matching receipts. Run a sync again.') }}</p>
                @endif
                @unless ($canRead)
                    <p class="rounded-md bg-amber-50 p-4 text-sm text-amber-900">{{ __('Documents are stored but not read: ANTHROPIC_API_KEY is not set.') }}</p>
                @endunless

                @if ($documents->contains(fn ($d) => in_array($d->status, \App\Models\Document::PENDING_STATUSES, true)))
                    <span class="sr-only" wire:poll.3s aria-hidden="true">{{ __('Reading status polling') }}</span>
                @endif

                <div class="flex flex-wrap items-center justify-between gap-3 text-sm text-gray-700">
                    <select wire:model.live="show" aria-label="{{ __('Show') }}" class="border-gray-300 rounded-md shadow-sm text-sm">
                        <option value="unattached">{{ __('Not attached') }}</option>
                        <option value="attached">{{ __('Attached') }}</option>
                        <option value="all">{{ __('All receipts') }}</option>
                    </select>
                    <div class="space-y-1 sm:text-right">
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
                </div>

                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    @if ($documents->isEmpty())
                        <p class="p-6 text-sm text-gray-500">{{ $show === 'unattached' ? __('No receipts waiting.') : __('No documents yet.') }}</p>
                    @else
                        <ul class="divide-y divide-gray-100">
                            @foreach ($documents as $document)
                                @php
                                    $publication = $document->publication?->status;
                                    [$badge, $colour] = match (true) {
                                        $publication === 'done' => [__('Attached to Xero'), 'bg-green-100 text-green-800'],
                                        $publication === 'pending' => [__('Attaching…'), 'bg-blue-50 text-blue-800'],
                                        $publication === 'failed' => [__('Attaching failed'), 'bg-red-50 text-red-800'],
                                        in_array($document->status, ['queued', 'extracting', 'received'], true) => [$document->statusLabel(), 'bg-gray-100 text-gray-600'],
                                        $document->status === 'failed' => [__('Reading failed'), 'bg-red-50 text-red-800'],
                                        in_array($document->kind, ['credit_note', 'statement'], true) => [__('Handle in Xero'), 'bg-gray-100 text-gray-600'],
                                        isset($matches[$document->id]) => [__('Match found'), 'bg-amber-100 text-amber-900'],
                                        default => [__('No match yet'), 'bg-gray-100 text-gray-600'],
                                    };
                                    $fileUrl = route('orgs.documents.file', [$organisation, $document->public_id]);
                                @endphp
                                <li wire:key="document-{{ $document->id }}">
                                    <button type="button" wire:click="open('{{ $document->public_id }}')" @class(['flex w-full items-center gap-3 p-3 text-left', 'bg-indigo-50' => $openDocument === $document->public_id, 'hover:bg-gray-50' => $openDocument !== $document->public_id])>
                                        <span class="flex h-16 w-12 shrink-0 items-center justify-center overflow-hidden rounded border border-gray-200 bg-gray-50 text-xs text-gray-500" aria-hidden="true">
                                            @if ($document->derived_path || ($document->mime !== 'application/pdf' && in_array($document->mime, \App\Models\Document::PREVIEWABLE_MIMES, true)))
                                                <img src="{{ $fileUrl }}" alt="" loading="lazy" class="h-full w-full object-cover object-top">
                                            @else
                                                {{ $document->mime === 'application/pdf' ? 'PDF' : 'FILE' }}
                                            @endif
                                        </span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block font-semibold text-gray-900 break-all">
                                                {{ $document->supplier_name ?: $document->original_filename }}
                                                @if ($document->total !== null) · {{ \App\Services\Documents\DocumentFields::display($document->total) }} {{ $document->currency_code }} @endif
                                            </span>
                                            <span class="block text-xs text-gray-500 break-all">
                                                {{ $document->original_filename }} · {{ $document->statusLabel() }} ·
                                                {{ $document->created_at->timezone(config('app.timezone'))->format('M j') }}
                                                @if ($document->uploader) · {{ $document->uploader->name }} @elseif ($document->source === 'email') · {{ __('by email') }} @endif
                                            </span>
                                        </span>
                                        <span class="shrink-0 rounded-full px-2.5 py-0.5 text-xs font-medium {{ $colour }}">{{ $badge }}</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                        <div class="p-3">{{ $documents->links() }}</div>
                    @endif
                </div>
            </div>

            @if ($current)
                <aside class="fixed inset-0 z-40 overflow-y-auto bg-white p-4 text-sm lg:static lg:z-auto lg:w-[26rem] lg:shrink-0 lg:overflow-visible lg:rounded-lg lg:border lg:border-gray-200 lg:p-5 lg:shadow-lg space-y-4"
                    aria-label="{{ __('Receipt details') }}" wire:key="panel-{{ $current->public_id }}" x-on:keydown.escape="$wire.closePanel()">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-base font-semibold break-all">{{ $current->supplier_name ?: $current->original_filename }}</p>
                            <p class="text-gray-500 break-all">{{ $current->original_filename }}</p>
                        </div>
                        <button type="button" wire:click="closePanel" class="px-2 text-2xl leading-none text-gray-400 hover:text-gray-700" aria-label="{{ __('Close') }}">×</button>
                    </div>
                    <livewire:org.document-review :organisation="$organisation" :document="$current->public_id" :key="'review-'.$current->public_id" />
                </aside>
            @endif
        </div>
    </div>
</div>
