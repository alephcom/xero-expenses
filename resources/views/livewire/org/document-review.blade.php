<div>
    <header class="bg-white shadow">
        <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8 flex flex-col gap-4 sm:flex-row sm:justify-between sm:items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight break-all">{{ $document->original_filename }}</h2>
            <a href="{{ route('orgs.documents', $organisation) }}" wire:navigate class="inline-flex justify-center items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50">
                {{ __('All documents') }}
            </a>
        </div>
    </header>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 grid gap-6 lg:grid-cols-3">
            @php($fileUrl = route('orgs.documents.file', [$organisation, $document->public_id]))
            @php($pending = in_array($document->status, \App\Models\Document::PENDING_STATUSES, true))
            <div class="lg:col-span-2 bg-white shadow-sm sm:rounded-lg p-2">
                @if ($document->mime === 'application/pdf')
                    <iframe src="{{ $fileUrl }}" title="{{ $document->original_filename }}" class="w-full h-[75vh]"></iframe>
                @elseif ($document->derived_path || in_array($document->mime, \App\Models\Document::PREVIEWABLE_MIMES, true))
                    <img src="{{ $fileUrl }}" alt="{{ $document->original_filename }}" class="max-w-full mx-auto">
                @else
                    <p class="p-4 text-sm text-gray-500">{{ __('This file type cannot be previewed yet. Download it to view.') }}</p>
                @endif
            </div>
            <div class="space-y-6 self-start min-w-0">
            <div class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 text-sm space-y-3">
                @if ($pending)
                    <span class="sr-only" wire:poll.3s aria-hidden="true">{{ __('Reading status polling') }}</span>
                @endif
                <p class="font-semibold" role="status">{{ $document->statusLabel() }}</p>
                @if ($document->failure_message)
                    <p class="text-red-700" role="alert">{{ $document->failure_message }}</p>
                @endif
                @if (! $canRead)
                    <p class="text-amber-900">{{ __('Reading is not set up: ANTHROPIC_API_KEY is not set.') }}</p>
                @elseif (! $pending)
                    <x-secondary-button type="button" wire:click="read" wire:loading.attr="disabled">
                        {{ $document->status === 'failed' ? __('Retry') : ($reading ? __('Read again') : __('Read document')) }}
                    </x-secondary-button>
                @endif

                @if ($reading)
                    @if ($reading->warnings)
                        <ul class="rounded-md bg-amber-50 p-3 text-amber-900 space-y-1">
                            @foreach ($reading->warnings as $warning)
                                <li>{{ $warning }}</li>
                            @endforeach
                        </ul>
                    @endif
                    <dl class="divide-y divide-gray-100">
                        @foreach ([
                            'kind' => __('Type'), 'supplier_name' => __('Supplier'), 'invoice_number' => __('Number'),
                            'document_date' => __('Date'), 'due_date' => __('Due'), 'currency' => __('Currency'),
                            'subtotal' => __('Subtotal'), 'gst' => __('GST'), 'hst' => __('HST'), 'pst' => __('PST/RST'), 'qst' => __('QST'),
                            'tip' => __('Tip'), 'rounding' => __('Rounding'), 'total' => __('Total'),
                            'supplier_tax_number' => __('GST/HST no.'), 'supplier_qst_number' => __('QST no.'), 'notes' => __('Notes'),
                        ] as $key => $label)
                            @if (($reading->data[$key] ?? '') !== '')
                                <div class="flex justify-between gap-4 py-1">
                                    <dt class="text-gray-500">{{ $label }}</dt>
                                    <dd class="text-right break-words min-w-0">{{ $reading->data[$key] }}</dd>
                                </div>
                            @endif
                        @endforeach
                    </dl>
                    @if (! empty($reading->data['lines']))
                        <p class="text-gray-500">{{ __('Lines') }}</p>
                        <ul class="divide-y divide-gray-100">
                            @foreach ($reading->data['lines'] as $line)
                                <li class="flex justify-between gap-4 py-1">
                                    <span class="break-words min-w-0">{{ $line['description'] ?? '' }}</span>
                                    <span>{{ $line['amount'] ?? '' }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <p class="text-xs text-gray-500">{{ __('Read automatically. Check it against the document.') }}</p>
                @endif
            </div>
            <div class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 text-sm space-y-2">
                <p><span class="text-gray-500">{{ __('Added') }}:</span> {{ $document->created_at->timezone(config('app.timezone'))->toDayDateTimeString() }}</p>
                <p><span class="text-gray-500">{{ __('Added by') }}:</span> {{ $document->uploader?->name ?? '—' }}</p>
                <p><span class="text-gray-500">{{ __('Size') }}:</span> {{ \Illuminate\Support\Number::fileSize($document->size, precision: 1) }}</p>
                <p class="pt-2 flex flex-wrap gap-4">
                    <a class="underline" href="{{ $fileUrl }}" target="_blank" rel="noopener">{{ __('Open') }}</a>
                    <a class="underline" href="{{ $fileUrl }}?download=1">{{ __('Download') }}</a>
                </p>
            </div>
            </div>
        </div>
    </div>
</div>
