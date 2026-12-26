<div class="space-y-4 text-sm">
    @php
        $fileUrl = route('orgs.documents.file', [$organisation, $document->public_id]);
        $matchable = $publication === null || $publication->status === 'failed';
        $summary = fn ($t) => $t->occurred_on->toDateString().' · '.number_format((float) $t->total, 2).' '.$t->currency_code;
        $typeLabel = fn ($t) => $t->source_kind === 'bill' ? __('Bill') : __('Spend money');
        $fields = [
            'invoice_number' => [__('Number'), 'text', false], 'due_date' => [__('Due'), 'date', false],
            'subtotal' => [__('Subtotal'), 'decimal', false], 'gst' => [__('GST'), 'decimal', false],
            'hst' => [__('HST'), 'decimal', false], 'pst' => [__('PST/RST'), 'decimal', false],
            'qst' => [__('QST'), 'decimal', false], 'tip' => [__('Tip'), 'decimal', false],
            'rounding' => [__('Rounding'), 'text', false],
            'supplier_tax_number' => [__('GST/HST no.'), 'text', true], 'supplier_qst_number' => [__('QST no.'), 'text', true],
        ];
    @endphp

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
    @if ($problem)
        <p class="rounded-md bg-red-50 p-3 text-red-800" role="alert">{{ $problem }}</p>
    @endif

    @if ($publication?->status === 'pending')
        <p class="rounded-md bg-blue-50 p-3 text-blue-900" role="status" wire:poll.3s="refreshAttaching">{{ __('Attaching to Xero…') }}</p>
    @elseif ($publication?->status === 'done')
        <div class="rounded-md bg-green-50 p-3 text-green-800" role="status">
            <p>
                {{ __('Attached to Xero') }}
                @if ($attachedTo) · {{ $typeLabel($attachedTo) }} {{ $summary($attachedTo) }} @endif
            </p>
            <p class="break-all text-gray-500">{{ $publication->attachment_filename }}</p>
            <p class="mt-1 flex flex-wrap gap-4 text-gray-900">
                @if ($attachedTo && $target === null)
                    <a class="underline" href="{{ route('orgs.expenses', [$organisation, 'purchase' => $attachedTo->source_kind.'|'.$attachedTo->xero_transaction_id, 'from' => $attachedTo->occurred_on->toDateString(), 'to' => $attachedTo->occurred_on->toDateString()]) }}" wire:navigate>{{ __('View purchase') }}</a>
                @endif
                @php $xeroUrl = app(\App\Services\Xero\XeroWebTransactionUrl::class)->forLine($organisation->xero_short_code, $publication->target_kind, $publication->xero_transaction_id); @endphp
                @if ($xeroUrl)
                    <a class="underline" href="{{ $xeroUrl }}" target="_blank" rel="noopener">{{ __('Open in Xero') }}</a>
                @endif
            </p>
        </div>
    @elseif ($publication?->error)
        <p class="rounded-md bg-red-50 p-3 text-red-800" role="alert">{{ $publication->error }}</p>
    @endif

    @if ($matchable && ! $pending)
        @if ($handledByHand)
            <p class="rounded-md bg-gray-50 p-3 text-gray-600">{{ __('Credit notes and statements are handled in Xero by hand.') }}</p>
        @elseif ($targetCandidate && $targetCandidate->reasons !== [])
            <p class="rounded-md bg-amber-50 p-3 text-amber-900"><span class="font-semibold">{{ __('Match found:') }}</span> {{ implode(', ', $targetCandidate->reasons) }}</p>
        @elseif ($document->document_date === null || $document->total === null)
            <p class="text-gray-500">{{ __('Save a date and a total to look for a match.') }}</p>
        @endif
    @endif

    <x-receipt-preview :organisation="$organisation" :document="$document" class="h-72" />

    @if (! $pending)
        <form wire:submit="save" class="space-y-3">
            <fieldset class="space-y-3" @disabled(! $canEdit)>
                <div class="grid grid-cols-6 gap-2">
                    @foreach ([
                        'supplier_name' => [__('Supplier'), 'text', 'col-span-6'], 'document_date' => [__('Date'), 'date', 'col-span-3'],
                        'total' => [__('Total'), 'decimal', 'col-span-2'], 'currency' => [__('Currency'), 'text', 'col-span-1'],
                    ] as $key => [$label, $type, $span])
                        <div class="min-w-0 {{ $span }}" wire:key="field-{{ $key }}">
                            <label for="{{ $key }}" class="block text-xs text-gray-500">{{ $label }}</label>
                            <x-text-input id="{{ $key }}" wire:model.blur="form.{{ $key }}" class="mt-1 w-full min-w-0 text-sm" type="{{ $type === 'date' ? 'date' : 'text' }}" inputmode="{{ $type === 'decimal' ? 'decimal' : 'text' }}" />
                            <x-input-error :messages="$errors->get('form.'.$key)" class="mt-1" />
                        </div>
                    @endforeach
                </div>

                <div x-data="{ details: false }" x-effect="if (@js($errors->any())) details = true">
                    <button type="button" class="text-xs font-semibold text-indigo-600" x-on:click="details = ! details" x-bind:aria-expanded="details">
                        {{ __('Tax, lines and other details') }} <span x-text="details ? '⌃' : '⌄'">⌄</span>
                    </button>
                    <div x-show="details" x-cloak class="mt-3 space-y-3">
                        <div>
                            <label for="kind" class="block text-xs text-gray-500">{{ __('Type') }}</label>
                            <select id="kind" wire:model.blur="form.kind" class="mt-1 w-full rounded-md border-gray-300 shadow-sm text-sm">
                                @foreach (['receipt' => __('Receipt'), 'invoice' => __('Invoice'), 'credit_note' => __('Credit note'), 'statement' => __('Statement'), 'other' => __('Other')] as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            @foreach ($fields as $key => [$label, $type, $wide])
                                <div @class(['min-w-0', 'col-span-2' => $wide]) wire:key="field-{{ $key }}">
                                    <label for="{{ $key }}" class="block text-xs text-gray-500">{{ $label }}</label>
                                    <x-text-input id="{{ $key }}" wire:model.blur="form.{{ $key }}" class="mt-1 w-full min-w-0 text-sm" type="{{ $type === 'date' ? 'date' : 'text' }}" inputmode="{{ $type === 'decimal' ? 'decimal' : 'text' }}" />
                                    <x-input-error :messages="$errors->get('form.'.$key)" class="mt-1" />
                                </div>
                            @endforeach
                        </div>
                        <div>
                            <label for="amounts_include_tax" class="block text-xs text-gray-500">{{ __('Line amounts include tax') }}</label>
                            <select id="amounts_include_tax" wire:model.blur="form.amounts_include_tax" class="mt-1 w-full rounded-md border-gray-300 shadow-sm text-sm">
                                <option value="unknown">{{ __('Not known') }}</option>
                                <option value="no">{{ __('No') }}</option>
                                <option value="yes">{{ __('Yes') }}</option>
                            </select>
                        </div>
                        <p class="text-xs text-gray-500">{{ __('Receipt lines') }}</p>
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
                    </div>
                </div>
            </fieldset>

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
            @if ($canEdit && $warnings && $matchable && ! $handledByHand && ($needsAccept || $errors->has('accept')))
                <label class="flex items-start gap-2">
                    <input type="checkbox" wire:model="accept" class="mt-0.5 rounded border-gray-300">
                    <span>{{ __('I have checked these warnings') }}</span>
                </label>
            @endif
            <x-input-error :messages="$errors->get('accept')" />

            @if ($matchable && ! $handledByHand)
                @php
                    $groups = $target !== null && $targetCandidate
                        ? [['', collect([$targetCandidate])]]
                        : [[__('Likely matches'), $result?->likely ?? collect()], [__('Other possibilities: check carefully'), $result?->others ?? collect()], [__('Found by your search'), $found]];
                @endphp
                @foreach ($groups as [$heading, $candidates])
                    @if ($candidates->isNotEmpty())
                        @if ($heading !== '')
                            <p class="text-gray-500">{{ $heading }}</p>
                        @endif
                        @foreach ($candidates as $candidate)
                            @php
                                $t = $candidate->transaction;
                                $suggestion = $result && $result->likely->concat($result->others)->contains(fn ($c) => $c->transaction->xero_transaction_id === $t->xero_transaction_id);
                            @endphp
                            <div @class(['space-y-1', 'rounded-md border border-gray-200 p-3' => $target === null]) wire:key="match-{{ $loop->parent->index }}-{{ $t->xero_transaction_id }}">
                                @if ($target === null)
                                    @if ($candidate === $result?->suggested)
                                        <p class="font-semibold text-green-800">{{ __('Suggested') }}</p>
                                    @endif
                                    <p class="font-medium break-words">{{ $candidate->contactName ?? __('No contact') }}</p>
                                    <p>{{ $typeLabel($t) }} · {{ $summary($t) }}</p>
                                    @if ($t->reference)
                                        <p class="text-gray-500 break-all">{{ $t->reference }}</p>
                                    @endif
                                    @if ($candidate->reasons !== [])
                                        <p class="text-gray-500">{{ implode(', ', $candidate->reasons) }}</p>
                                    @endif
                                @endif
                                @if (in_array($t->xero_transaction_id, $taken, true))
                                    <p class="text-amber-900">{{ __('Another document here is already attached to this one.') }}</p>
                                @elseif ($t->has_attachments)
                                    <p class="text-amber-900">{{ __('This already has an attachment in Xero.') }}</p>
                                @endif
                                @if ($canEdit)
                                    <div class="flex flex-wrap gap-2">
                                        <x-primary-button type="button" wire:click="attach('{{ $t->xero_transaction_id }}')" wire:loading.attr="disabled"
                                            wire:confirm="{{ __('Attach this file in Xero to :transaction? It cannot be removed from here.', ['transaction' => $summary($t)]) }}">
                                            {{ $target !== null ? __('Attach to this purchase') : __('Attach') }}
                                        </x-primary-button>
                                        @if ($suggestion)
                                            <x-secondary-button type="button" wire:click="dismiss('{{ $t->xero_transaction_id }}')" wire:loading.attr="disabled">{{ __('Not this one') }}</x-secondary-button>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    @endif
                @endforeach

                @if ($target === null && $canEdit)
                    @if (($result?->likely->isEmpty() ?? true) && $document->document_date !== null && $document->total !== null)
                        <p class="text-gray-500">{{ __('No matching transaction yet. Only what your last syncs brought in from Xero is searched.') }}</p>
                    @endif
                    <div>
                        <label for="purchase-search" class="block text-xs font-semibold text-indigo-600">{{ __('Search purchases to match by hand') }}</label>
                        <x-text-input id="purchase-search" type="search" class="mt-1 w-full text-sm" wire:model.live.debounce.400ms="purchaseSearch" x-on:keydown.enter.prevent="" placeholder="{{ __('Supplier, reference or amount') }}" />
                        @if (trim($purchaseSearch) !== '' && $found->isEmpty())
                            <p class="mt-1 text-gray-500">{{ __('No matches') }}</p>
                        @endif
                    </div>
                @endif
            @endif

            @if ($canEdit)
                <div class="flex flex-wrap gap-3">
                    <x-secondary-button type="submit" wire:loading.attr="disabled">{{ __('Save') }}</x-secondary-button>
                </div>
                @if ($reading && $document->edited_at)
                    <button type="button" wire:click="useReading" wire:confirm="{{ __('Replace your changes with what was read from the document?') }}" class="underline text-gray-500">
                        {{ __('Undo my changes and use the reading') }}
                    </button>
                @endif
            @endif
        </form>
    @endif

    <div class="border-t border-gray-200 pt-3 text-xs text-gray-500 space-y-1">
        <p>{{ __('Added') }} {{ $document->created_at->timezone(config('app.timezone'))->toDayDateTimeString() }} · {{ $document->uploader?->name ?? '—' }} · {{ \Illuminate\Support\Number::fileSize($document->size, precision: 1) }}</p>
        <p class="flex gap-4 text-gray-700">
            <a class="underline" href="{{ $fileUrl }}" target="_blank" rel="noopener">{{ __('Open') }}</a>
            <a class="underline" href="{{ $fileUrl }}?download=1">{{ __('Download') }}</a>
        </p>
        <details>
            <summary class="cursor-pointer">{{ __('History') }}</summary>
            <ul class="mt-2 space-y-1">
                @foreach ($history as $event)
                    <li class="break-words">{{ $event->label() }} · {{ $event->user?->name ?? '—' }}, {{ $event->created_at->timezone(config('app.timezone'))->toDayDateTimeString() }}</li>
                @endforeach
            </ul>
        </details>
    </div>
</div>
