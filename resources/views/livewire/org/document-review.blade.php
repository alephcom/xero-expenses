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
            <div class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 text-sm space-y-4">
                @if ($pending)
                    <span class="sr-only" wire:poll.3s="refreshReading" aria-hidden="true">{{ __('Reading status polling') }}</span>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="font-semibold" role="status">{{ $document->statusLabel() }}</p>
                    @if ($canRead && ! $pending && $canEdit)
                        <x-secondary-button type="button" wire:click="read" wire:loading.attr="disabled">
                            {{ $document->status === 'failed' ? __('Retry') : ($reading ? __('Read again') : __('Read document')) }}
                        </x-secondary-button>
                    @endif
                </div>
                @if ($document->failure_message)
                    <p class="text-red-700" role="alert">{{ $document->failure_message }}</p>
                @endif
                @if (! $canRead)
                    <p class="text-amber-900">{{ __('Reading is not set up: ANTHROPIC_API_KEY is not set. You can type the values in.') }}</p>
                @endif
                @if ($notice)
                    <p class="rounded-md bg-blue-50 p-3 text-blue-900" role="status">{{ $notice }}</p>
                @endif

                @if (! $pending)
                    <form wire:submit="save" class="space-y-3">
                        @if ($warnings)
                            <ul class="rounded-md bg-amber-50 p-3 text-amber-900 space-y-1">
                                @foreach ($warnings as $warning)
                                    <li>{{ $warning }}</li>
                                @endforeach
                            </ul>
                        @endif
                        @foreach ($duplicates as $match)
                            <p><a class="underline break-all" href="{{ route('orgs.documents.show', [$organisation, $match['document']->public_id]) }}" target="_blank" rel="noopener">{{ __('Open :file', ['file' => $match['document']->original_filename]) }}</a></p>
                        @endforeach
                        @if (($reading?->data['notes'] ?? '') !== '')
                            <p class="text-gray-500 break-words">{{ __('Note from reading') }}: {{ $reading->data['notes'] }}</p>
                        @endif

                        <fieldset class="space-y-3" @disabled(! $canEdit)>
                            <div>
                                <label for="kind" class="block text-gray-500">{{ __('Type') }}</label>
                                <select id="kind" wire:model.blur="form.kind" class="mt-1 w-full rounded-md border-gray-300 shadow-sm text-sm">
                                    @foreach (['receipt' => __('Receipt'), 'invoice' => __('Invoice'), 'credit_note' => __('Credit note'), 'statement' => __('Statement'), 'other' => __('Other')] as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                @foreach ([
                                    'supplier_name' => [__('Supplier'), 'text', true], 'invoice_number' => [__('Number'), 'text', false],
                                    'currency' => [__('Currency'), 'text', false], 'document_date' => [__('Date'), 'date', false],
                                    'due_date' => [__('Due'), 'date', false], 'subtotal' => [__('Subtotal'), 'decimal', false],
                                    'gst' => [__('GST'), 'decimal', false], 'hst' => [__('HST'), 'decimal', false],
                                    'pst' => [__('PST/RST'), 'decimal', false], 'qst' => [__('QST'), 'decimal', false],
                                    'tip' => [__('Tip'), 'decimal', false], 'rounding' => [__('Rounding'), 'text', false],
                                    'total' => [__('Total'), 'decimal', true],
                                    'supplier_tax_number' => [__('GST/HST no.'), 'text', true], 'supplier_qst_number' => [__('QST no.'), 'text', true],
                                ] as $key => [$label, $type, $wide])
                                    <div @class(['min-w-0', 'col-span-2' => $wide]) wire:key="field-{{ $key }}">
                                        <label for="{{ $key }}" class="block text-gray-500">{{ $label }}</label>
                                        <x-text-input id="{{ $key }}" wire:model.blur="form.{{ $key }}" class="mt-1 w-full min-w-0 text-sm"
                                            type="{{ $type === 'date' ? 'date' : 'text' }}" inputmode="{{ $type === 'decimal' ? 'decimal' : 'text' }}" />
                                        <x-input-error :messages="$errors->get('form.'.$key)" class="mt-1" />
                                    </div>
                                @endforeach
                            </div>
                            <div>
                                <label for="amounts_include_tax" class="block text-gray-500">{{ __('Line amounts include tax') }}</label>
                                <select id="amounts_include_tax" wire:model.blur="form.amounts_include_tax" class="mt-1 w-full rounded-md border-gray-300 shadow-sm text-sm">
                                    <option value="unknown">{{ __('Not known') }}</option>
                                    <option value="no">{{ __('No') }}</option>
                                    <option value="yes">{{ __('Yes') }}</option>
                                </select>
                            </div>

                            <p class="text-gray-500">{{ __('Lines') }}</p>
                            @foreach ($lines as $index => $line)
                                <div class="rounded-md border border-gray-200 p-2 space-y-2" wire:key="line-{{ $index }}">
                                    <x-text-input wire:model.blur="lines.{{ $index }}.description" class="w-full text-sm" aria-label="{{ __('Description') }}" placeholder="{{ __('Description') }}" />
                                    <div class="grid grid-cols-3 gap-2">
                                        @foreach (['quantity' => __('Qty'), 'unit_amount' => __('Price'), 'amount' => __('Amount')] as $key => $label)
                                            <div class="min-w-0">
                                                <x-text-input wire:model.blur="lines.{{ $index }}.{{ $key }}" class="w-full min-w-0 text-sm" inputmode="decimal" aria-label="{{ $label }}" placeholder="{{ $label }}" />
                                                <x-input-error :messages="$errors->get('lines.'.$index.'.'.$key)" class="mt-1" />
                                            </div>
                                        @endforeach
                                    </div>
                                    @if ($canEdit)
                                        <button type="button" wire:click="removeLine({{ $index }})" class="text-red-700 underline">{{ __('Remove line') }}</button>
                                    @endif
                                </div>
                            @endforeach
                            @if ($canEdit)
                                <button type="button" wire:click="addLine" class="underline">{{ __('Add line') }}</button>
                            @endif
                        </fieldset>

                        @if ($canEdit)
                            @if ($warnings)
                                <label class="flex items-start gap-2">
                                    <input type="checkbox" wire:model="accept" class="mt-0.5 rounded border-gray-300">
                                    <span>{{ __('I have checked these warnings') }}</span>
                                </label>
                            @endif
                            <x-input-error :messages="$errors->get('accept')" />
                            <div class="flex flex-wrap gap-3">
                                <x-secondary-button type="submit" wire:loading.attr="disabled">{{ __('Save') }}</x-secondary-button>
                                @if ($document->status !== 'ready')
                                    <x-primary-button type="button" wire:click="markReady" wire:loading.attr="disabled">{{ __('Mark as ready') }}</x-primary-button>
                                @endif
                            </div>
                            @if ($reading && $document->edited_at)
                                <button type="button" wire:click="useReading" wire:confirm="{{ __('Replace your changes with what was read from the document?') }}" class="underline text-gray-500">
                                    {{ __('Undo my changes and use the reading') }}
                                </button>
                            @endif
                        @endif
                    </form>
                @endif
            </div>
            @if (! $pending)
                <livewire:org.document-matches :organisation="$organisation" :document-id="$document->public_id"
                    :key="'matches-'.$document->revision.'-'.$document->status" />
            @endif
            <div class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 text-sm space-y-2">
                <p><span class="text-gray-500">{{ __('Added') }}:</span> {{ $document->created_at->timezone(config('app.timezone'))->toDayDateTimeString() }}</p>
                <p><span class="text-gray-500">{{ __('Added by') }}:</span> {{ $document->uploader?->name ?? '—' }}</p>
                <p><span class="text-gray-500">{{ __('Size') }}:</span> {{ \Illuminate\Support\Number::fileSize($document->size, precision: 1) }}</p>
                <p class="pt-2 flex flex-wrap gap-4">
                    <a class="underline" href="{{ $fileUrl }}" target="_blank" rel="noopener">{{ __('Open') }}</a>
                    <a class="underline" href="{{ $fileUrl }}?download=1">{{ __('Download') }}</a>
                </p>
                <details class="pt-2">
                    <summary class="cursor-pointer text-gray-500">{{ __('History') }}</summary>
                    <ul class="mt-2 space-y-1">
                        @foreach ($history as $event)
                            <li class="break-words">{{ $event->label() }} <span class="text-gray-500">· {{ $event->user?->name ?? '—' }}, {{ $event->created_at->timezone(config('app.timezone'))->toDayDateTimeString() }}</span></li>
                        @endforeach
                    </ul>
                </details>
            </div>
            </div>
        </div>
    </div>
</div>
