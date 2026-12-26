@php
    $key = [$line->source_kind, $line->parent_transaction_id, $line->line_item_id];
    $expanded = $this->isLineExpanded($line);
    $billableLocked = ! empty($line->billable_link_target_transaction_id);
    $editorId = 'exp-line-detail-'.$line->id;
@endphp
<div class="rounded-md border border-gray-200" wire:key="editor-{{ implode('-', $key) }}">
    <button type="button" class="flex w-full items-start justify-between gap-3 p-3 text-left" aria-expanded="{{ $expanded ? 'true' : 'false' }}" aria-controls="{{ $editorId }}"
        wire:click="toggleExpandedLine(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id))">
        <span class="min-w-0 break-words">{{ $line->description !== null && $line->description !== '' ? $line->description : '—' }}</span>
        <span class="whitespace-nowrap tabular-nums">{{ number_format((float) $line->line_amount, 2) }} <span class="text-gray-400">{{ $expanded ? '⌃' : '⌄' }}</span></span>
    </button>
    @if ($expanded)
        <div id="{{ $editorId }}" class="space-y-3 border-t border-gray-100 p-3">
            <p class="text-xs text-gray-500">
                <span class="font-mono tabular-nums">{{ $line->account_code ?: '—' }}</span>
                @if (! empty($line->account_name)) — {{ $line->account_name }} @endif
            </p>
            <div class="flex gap-5">
                <label class="inline-flex items-center gap-2">
                    <input type="checkbox" class="rounded border-gray-300 text-indigo-600" @checked((bool) $line->is_reviewed)
                        wire:change="toggleReviewed(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), $event.target.checked)">
                    {{ __('Reviewed') }}
                </label>
                <label class="inline-flex items-center gap-2">
                    <input type="checkbox" class="rounded border-gray-300 text-indigo-600 disabled:opacity-50" @checked($billableLocked || (bool) $line->needs_invoicing)
                        @if ($billableLocked) disabled title="{{ __('This line is already on a sales invoice in Xero.') }}" @endif
                        wire:change="toggleNeedsInvoicing(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), $event.target.checked)">
                    {{ __('Invoice') }}
                </label>
            </div>
            @if ($line->linked_contact_name)
                <p class="text-xs text-gray-600">{{ __('Linked customer') }}: {{ $line->linked_contact_name }}</p>
            @endif
            <div class="relative min-w-0">
                <p class="text-xs text-gray-500 mb-1">{{ __('Invoice to') }}</p>
                @if ($billableLocked)
                    <p class="text-sm text-gray-700">{{ $line->selected_contact_name ?: '—' }}</p>
                    <p class="text-xs text-amber-800 mt-2">{{ __('This expense is already on a sales invoice in Xero. Invoice-to cannot be changed here.') }}</p>
                @else
<div
                                                            class="relative max-w-xl"
                                                            x-data="{
                                                                open: false,
                                                                q: '',
                                                                selectedId: @js((string) ($line->selected_contact_id ?? '')),
                                                                label: @js($line->selected_contact_name ?? ''),
                                                                init() {
                                                                    this.q = this.label || '';
                                                                },
                                                                get filtered() {
                                                                    const store = Alpine.store('xeroExpReviewContacts');
                                                                    const list = store && store.list ? store.list : [];
                                                                    const needle = (this.q || '').toLowerCase();
                                                                    return list.filter(c => (c.name || '').toLowerCase().includes(needle)).slice(0, 80);
                                                                },
                                                                pick(c) {
                                                                    this.selectedId = c.id;
                                                                    this.label = c.name;
                                                                    this.q = c.name;
                                                                    this.open = false;
                                                                    $wire.updateSelectedContact(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), c.id);
                                                                },
                                                                clearSelection() {
                                                                    this.selectedId = '';
                                                                    this.label = '';
                                                                    this.q = '';
                                                                    this.open = false;
                                                                    $wire.updateSelectedContact(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), '');
                                                                },
                                                            }"
                                                            @click.outside="open = false"
                                                        >
                                                            <div class="flex gap-1">
                                                                <input
                                                                    type="text"
                                                                    class="block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm bg-white"
                                                                    x-model="q"
                                                                    @focus="open = true"
                                                                    @keydown.escape.prevent="open = false"
                                                                    autocomplete="off"
                                                                    placeholder="{{ __('Search contacts…') }}"
                                                                />
                                                                <button
                                                                    type="button"
                                                                    class="shrink-0 px-2 py-1 text-xs text-gray-500 border border-gray-300 rounded-md hover:bg-gray-50 bg-white"
                                                                    @click="clearSelection()"
                                                                    title="{{ __('Clear') }}"
                                                                >×</button>
                                                            </div>
                                                            <ul
                                                                x-show="open"
                                                                x-cloak
                                                                class="absolute z-20 mt-1 max-h-48 w-full overflow-auto rounded-md border border-gray-200 bg-white py-1 shadow-lg"
                                                            >
                                                                <template x-for="c in filtered" :key="c.id">
                                                                    <li>
                                                                        <button
                                                                            type="button"
                                                                            class="w-full px-3 py-1.5 text-left text-sm hover:bg-indigo-50"
                                                                            x-text="c.name"
                                                                            @click="pick(c)"
                                                                        ></button>
                                                                    </li>
                                                                </template>
                                                                <li x-show="filtered.length === 0" class="px-3 py-2 text-xs text-gray-500">{{ __('No matches') }}</li>
                                                            </ul>
                                                        </div>
                @endif
            </div>
            <div>
                <label for="notes-{{ $line->id }}" class="block text-xs text-gray-500">{{ __('Notes') }}</label>
                <input id="notes-{{ $line->id }}" type="text" maxlength="{{ \App\Livewire\Org\ExpenseLineReview::MAX_NOTES_LENGTH }}"
                    class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm" value="{{ $line->notes }}"
                    wire:blur="updateNotes(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), $event.target.value)">
            </div>
            @if ($pushError = \App\Models\LineReview::describePushErrors($line->xero_push_error, $line->xero_note_push_error))
                <div class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800" role="alert">
                    <p class="font-medium">{{ __('Could not update Xero') }}</p>
                    <p class="mt-1 text-red-700 whitespace-pre-wrap break-words">{{ $pushError }}</p>
                </div>
            @endif
        </div>
    @endif
</div>
