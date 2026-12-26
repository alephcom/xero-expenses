<div x-data x-init="Alpine.store('xeroExpReviewContacts', { list: [] }); $wire.loadContactsForPicker().then(list => { Alpine.store('xeroExpReviewContacts').list = list; })">
    <x-workspace-header :organisation="$organisation" tab="expenses" :unmatched="$unmatchedCount" :syncing="$activeSyncRunId !== null" />

    @php
        $open = $panel !== null;
        // With the panel open the list is narrow: only what identifies a purchase stays.
        $cols = $open ? ['total'] : $visibleCols;
        $has = fn (string $col): bool => in_array($col, $cols, true);
        $showAccount = ! $open && in_array('account', $columnToggles, true);
        $colCount = 2 + count($cols);
        $linesByPurchase = $rows->groupBy(fn ($row) => \App\Livewire\Org\ExpenseLineReview::parentGroupKey($row));
        $arrow = $sortDirection === 'asc' ? '↑' : '↓';
    @endphp

    <div class="py-6">
        @if ($activeSyncRunId)
            <span class="sr-only" wire:poll.2s="pollSyncStatus" aria-hidden="true">{{ __('Sync status polling') }}</span>
        @endif
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex gap-4 items-start">
            <div class="min-w-0 flex-1 space-y-4">
                @foreach (['status' => 'bg-green-50 text-green-800', 'sync_status_warning' => 'bg-amber-50 text-amber-900', 'sync_error' => 'bg-red-50 text-red-800', 'billable_expense_locked' => 'bg-amber-50 text-amber-900'] as $flash => $colour)
                    @if (session($flash))
                        <div class="rounded-md p-4 text-sm {{ $colour }}" role="{{ $flash === 'sync_error' ? 'alert' : 'status' }}">{{ session($flash) }}</div>
                    @endif
                @endforeach

                @if (! $open)
                    <x-upload-results :organisation="$organisation" :results="$results" :errors="$errors" />
                @endif

                @if ($activeSyncRun && in_array($activeSyncRun->status, ['queued', 'running'], true))
                    <div class="rounded-md border border-indigo-100 bg-indigo-50 p-4 text-sm text-indigo-950" role="status" aria-live="polite">
                        <p class="font-medium">{{ __('Sync in progress') }}</p>
                        <p class="mt-1 text-indigo-900/90">
                            {{ $organisation->name }} — {{ __('Period') }}:
                            {{ $activeSyncRun->date_from?->toDateString() ?? '—' }} → {{ $activeSyncRun->date_to?->toDateString() ?? '—' }}
                        </p>
                        <p class="mt-1 text-indigo-800/90">{{ $activeSyncRunStepLabel }}</p>
                    </div>
                @endif

                <div x-data="{ more: @js($hasLink !== 'all' || $needsInvoicingFilter !== 'all' || $datePreset === 'custom'), columns: false }" class="space-y-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <select id="datePreset" wire:model.live="datePreset" aria-label="{{ __('Period') }}" class="border-gray-300 rounded-md shadow-sm text-sm">
                            <option value="last_week">{{ __('Last week') }}</option>
                            <option value="last_month">{{ __('Last month') }}</option>
                            <option value="last_quarter">{{ __('Last quarter') }}</option>
                            <option value="last_year">{{ __('Last year') }}</option>
                            <option value="custom">{{ __('Custom') }}</option>
                        </select>
                        <select wire:model.live="receiptFilter" aria-label="{{ __('Receipt') }}" class="border-gray-300 rounded-md shadow-sm text-sm">
                            <option value="all">{{ __('Receipt: All') }}</option>
                            <option value="missing">{{ __('Receipt: Missing') }}</option>
                            <option value="match">{{ __('Receipt: Match found') }}</option>
                            <option value="attached">{{ __('Receipt: In Xero') }}</option>
                            <option value="not_needed">{{ __('Receipt: Not needed') }}</option>
                        </select>
                        <select wire:model.live="reviewedFilter" aria-label="{{ __('Reviewed') }}" class="border-gray-300 rounded-md shadow-sm text-sm">
                            <option value="all">{{ __('Reviewed: All') }}</option>
                            <option value="yes">{{ __('Reviewed') }}</option>
                            <option value="no">{{ __('Not reviewed') }}</option>
                        </select>
                        <x-text-input type="search" class="{{ $open ? 'order-first w-full' : 'min-w-[16rem] flex-1' }} text-sm" wire:model.live.debounce.400ms="search" aria-label="{{ __('Search') }}" placeholder="{{ __('Search supplier, description, account…') }}" />
                        <x-secondary-button type="button" x-on:click="more = ! more" x-bind:aria-expanded="more">{{ __('More filters') }}</x-secondary-button>
                        <x-secondary-button type="button" class="hidden md:inline-flex" x-on:click="columns = ! columns" x-bind:aria-expanded="columns">{{ __('Columns') }}</x-secondary-button>
                    </div>

                    <div x-show="more" x-cloak class="grid grid-cols-2 gap-3 rounded-lg bg-white p-4 shadow-sm lg:grid-cols-4">
                        <div>
                            <x-input-label for="dateFrom" :value="__('From')" />
                            <x-text-input id="dateFrom" type="date" class="mt-1 block w-full text-sm" wire:model.live="dateFrom" />
                        </div>
                        <div>
                            <x-input-label for="dateTo" :value="__('To')" />
                            <x-text-input id="dateTo" type="date" class="mt-1 block w-full text-sm" wire:model.live="dateTo" />
                        </div>
                        <div>
                            <x-input-label for="hasLink" :value="__('Xero customer link')" />
                            <select id="hasLink" wire:model.live="hasLink" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm">
                                <option value="all">{{ __('All') }}</option>
                                <option value="yes">{{ __('Linked') }}</option>
                                <option value="no">{{ __('Not linked') }}</option>
                            </select>
                        </div>
                        <div>
                            <x-input-label for="needsInvoicingFilter" :value="__('Needs invoicing')" />
                            <select id="needsInvoicingFilter" wire:model.live="needsInvoicingFilter" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-sm">
                                <option value="all">{{ __('All') }}</option>
                                <option value="yes">{{ __('Yes') }}</option>
                                <option value="no">{{ __('No') }}</option>
                            </select>
                        </div>
                    </div>

                    <div x-show="columns" x-cloak class="flex flex-wrap gap-x-5 gap-y-2 rounded-lg bg-white p-4 shadow-sm">
                        @foreach ($optionalColumnsForPicker as $option)
                            <label class="inline-flex items-center gap-2 text-sm text-gray-600 cursor-pointer">
                                <input type="checkbox" wire:model.live="columnToggles" value="{{ $option['key'] }}" class="rounded border-gray-300 text-indigo-600">
                                <span>{{ $option['label'] }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                <div>
                    <x-organisation-expense-totals class="!flex flex-wrap !gap-x-8 !text-sm [&>div]:flex [&>div]:gap-1.5" :stats="$organisationExpenseTotalsStats" />
                    <p class="text-xs text-gray-400">{{ __('All synced expense lines (not limited to the period).') }}</p>
                </div>

                @if (count($selected) > 0)
                    <div class="sticky top-0 z-20 flex flex-wrap items-center gap-2 rounded-md border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm shadow-sm" role="region" aria-label="{{ __('Bulk actions') }}">
                        <span class="font-medium text-indigo-950" aria-live="polite">{{ trans_choice(':count line selected|:count lines selected', count($selected)) }}</span>
                        <x-secondary-button type="button" wire:click="bulkSetReviewed(true)" wire:loading.attr="disabled">{{ __('Mark reviewed') }}</x-secondary-button>
                        <x-secondary-button type="button" wire:click="bulkSetReviewed(false)" wire:loading.attr="disabled">{{ __('Mark not reviewed') }}</x-secondary-button>
                        <x-secondary-button type="button" wire:click="bulkSetNeedsInvoicing(true)" wire:loading.attr="disabled">{{ __('Needs invoicing') }}</x-secondary-button>
                        <x-secondary-button type="button" wire:click="bulkSetNeedsInvoicing(false)" wire:loading.attr="disabled">{{ __('Clear invoicing') }}</x-secondary-button>
                        <button type="button" wire:click="clearSelection" class="ml-auto text-indigo-800 underline hover:text-indigo-950">{{ __('Clear selection') }}</button>
                    </div>
                @endif

                @if ($purchases->isEmpty())
                    <p class="rounded-lg bg-white p-10 text-center text-sm text-gray-500 shadow-sm">
                        {{ __('No expense lines in this range. Connect Xero, run a sync, and ensure SPEND or ACCPAY lines use expense-type accounts.') }}
                    </p>
                @else
                    {{-- Phones: one card per purchase. --}}
                    <ul class="space-y-2 md:hidden">
                        @foreach ($purchases as $purchase)
                            <li wire:key="card-{{ $purchase->source_kind }}-{{ $purchase->parent_transaction_id }}">
                                <button type="button" class="block w-full rounded-lg bg-white p-4 text-left text-sm shadow-sm"
                                    wire:click="openPanel(@js($purchase->source_kind), @js($purchase->parent_transaction_id))">
                                    <span class="flex justify-between gap-3 font-semibold">
                                        <span class="min-w-0 truncate">{{ $purchase->contact_name ?? __('No contact') }}</span>
                                        <span class="whitespace-nowrap tabular-nums">{{ number_format((float) $purchase->total, 2) }}</span>
                                    </span>
                                    <span class="mt-2 flex items-center justify-between gap-3">
                                        <span class="text-gray-500">{{ \Illuminate\Support\Carbon::parse($purchase->occurred_on)->format('M j') }} · {{ trans_choice(':count line|:count lines', $purchase->line_count) }}</span>
                                        <x-receipt-badge :status="$receiptStatuses[$purchase->source_kind.'|'.$purchase->parent_transaction_id]" />
                                    </span>
                                </button>
                            </li>
                        @endforeach
                    </ul>

                    <div class="hidden overflow-x-auto rounded-lg bg-white shadow-sm md:block">
                        <table class="min-w-full text-sm">
                            <thead class="bg-gray-50 text-gray-600">
                                <tr>
                                    <th scope="col" class="w-10 px-3 py-3 text-left">
                                        @can('updateReviews', $organisation)
                                            <input wire:key="select-all-{{ count($selected) }}-{{ count($pageSelectionKeys) }}" type="checkbox" class="rounded border-gray-300 text-indigo-600"
                                                aria-label="{{ __('Select all lines on this page') }}"
                                                @checked(count($pageSelectionKeys) > 0 && count($selected) === count($pageSelectionKeys))
                                                x-on:change="$wire.$set('selected', $event.target.checked ? @js($pageSelectionKeys) : [])">
                                        @endcan
                                    </th>
                                    <th scope="col" class="px-3 py-3 text-left font-medium">
                                        @foreach (array_filter(['occurred_on' => __('Date'), 'parent_contact_name' => __('Supplier'), 'description' => __('Description'), 'account_code' => $showAccount ? __('Account') : null]) as $column => $label)
                                            <button type="button" wire:click="sort('{{ $column }}')" class="mr-3 font-medium hover:text-gray-900">{{ $label }} @if ($sortColumn === $column)<span class="text-indigo-600" aria-hidden="true">{{ $arrow }}</span>@endif</button>
                                        @endforeach
                                    </th>
                                    @foreach ($cols as $col)
                                        @php
                                            [$label, $sortBy] = match ($col) {
                                                'type' => [__('Type'), 'source_kind'],
                                                'ref' => [__('Ref'), 'parent_reference'],
                                                'total' => [__('Total'), 'line_amount'],
                                                'receipt' => [__('Receipt'), null],
                                                'xero' => [__('Xero'), null],
                                                'linked' => [__('Linked customer'), 'linked_contact_name'],
                                                'reviewed' => [__('Reviewed'), 'is_reviewed'],
                                                'invoice' => [__('Invoice'), null],
                                                'invoice_to' => [__('Invoice to'), 'selected_contact_name'],
                                                'notes' => [__('Notes'), 'notes'],
                                            };
                                        @endphp
                                        <th scope="col" @class(['px-3 py-3 font-medium whitespace-nowrap', 'text-right' => $col === 'total', 'text-center' => in_array($col, ['reviewed', 'invoice']), 'text-left' => ! in_array($col, ['total', 'reviewed', 'invoice'])])>
                                            @if ($sortBy)
                                                <button type="button" wire:click="sort('{{ $sortBy }}')" class="font-medium hover:text-gray-900">{{ $label }} @if ($sortColumn === $sortBy)<span class="text-indigo-600" aria-hidden="true">{{ $arrow }}</span>@endif</button>
                                            @else
                                                {{ $label }}
                                            @endif
                                        </th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($purchases as $purchase)
                                    @php
                                        $groupKey = $purchase->source_kind.'|'.$purchase->parent_transaction_id;
                                        $lines = $linesByPurchase->get($groupKey, collect());
                                        $status = $receiptStatuses[$groupKey];
                                        $isOpen = $openPurchase === $groupKey;
                                        $lineKeys = $lines->map(fn ($line) => $groupKey.'|'.$line->line_item_id)->all();
                                        $xeroUrl = $xeroWebTransactionUrl->forLine($organisation->xero_short_code, $purchase->source_kind, (string) $purchase->parent_transaction_id);
                                    @endphp
                                    <tr wire:key="purchase-{{ $purchase->source_kind }}-{{ $purchase->parent_transaction_id }}" @class(['border-t-2 border-gray-200', 'bg-indigo-100' => $isOpen, 'bg-gray-50' => ! $isOpen])>
                                        <td class="px-3 py-2 align-top">
                                            @can('updateReviews', $organisation)
                                                <input type="checkbox" class="rounded border-gray-300 text-indigo-600" aria-label="{{ __('Select purchase') }}"
                                                    @checked($lineKeys !== [] && array_diff($lineKeys, $selected) === [])
                                                    wire:key="select-{{ $groupKey }}-{{ count(array_intersect($lineKeys, $selected)) }}"
                                                    x-on:change="$wire.$set('selected', $event.target.checked ? [...new Set([...$wire.selected, ...@js($lineKeys)])] : $wire.selected.filter(k => ! @js($lineKeys).includes(k)))">
                                            @endcan
                                        </td>
                                        <td class="px-3 py-2 align-top">
                                            <button type="button" class="text-left hover:underline" wire:click="openPanel(@js($purchase->source_kind), @js($purchase->parent_transaction_id))">
                                                <span class="mr-3 whitespace-nowrap text-gray-500">{{ \Illuminate\Support\Carbon::parse($purchase->occurred_on)->format(\Illuminate\Support\Carbon::parse($purchase->occurred_on)->isCurrentYear() ? 'M j' : 'M j, Y') }}</span>
                                                <span class="font-semibold">{{ $purchase->contact_name ?? __('No contact') }}</span>
                                            </button>
                                            @if ($open)
                                                <div class="mt-1"><x-receipt-badge :status="$status" /></div>
                                            @endif
                                        </td>
                                        @foreach ($cols as $col)
                                            <td @class(['px-3 py-2 align-top', 'text-right font-semibold tabular-nums whitespace-nowrap' => $col === 'total'])>
                                                @switch($col)
                                                    @case('type') {{ $purchase->source_kind === 'bill' ? __('Bill') : __('Spend') }} @break
                                                    @case('ref') <span class="text-gray-600">{{ $purchase->parent_reference }}</span> @break
                                                    @case('total') {{ number_format((float) $purchase->total, 2) }} <span class="font-normal text-gray-400">{{ $purchase->currency_code }}</span> @break
                                                    @case('receipt')
                                                        <x-receipt-badge :status="$status" />
                                                        @if (in_array($status, ['match', 'failed', 'missing'], true))
                                                            <button type="button" class="ml-2 text-xs font-semibold text-indigo-600" wire:click="openPanel(@js($purchase->source_kind), @js($purchase->parent_transaction_id))">{{ $status === 'missing' ? __('+ Add') : __('Review') }}</button>
                                                        @endif
                                                        @break
                                                    @case('xero')
                                                        @if ($xeroUrl)
                                                            <a href="{{ $xeroUrl }}" target="_blank" rel="noopener noreferrer" class="whitespace-nowrap text-xs font-medium text-indigo-600">{{ __('Open in Xero') }}</a>
                                                        @endif
                                                        @break
                                                @endswitch
                                            </td>
                                        @endforeach
                                    </tr>
                                    @foreach ($lines as $line)
                                        @php $billableLocked = ! empty($line->billable_link_target_transaction_id); @endphp
                                        <tr wire:key="el-{{ $line->source_kind }}-{{ $line->parent_transaction_id }}-{{ $line->line_item_id }}" class="border-t border-gray-100"
                                            data-parent-group="{{ $groupKey }}" data-parent-group-start="{{ $loop->first ? '1' : '0' }}" data-parent-group-end="{{ $loop->last ? '1' : '0' }}">
                                            <td class="px-3 py-2 align-top">
                                                @can('updateReviews', $organisation)
                                                    <input type="checkbox" class="rounded border-gray-300 text-indigo-600" aria-label="{{ __('Select line') }}"
                                                        value="{{ $groupKey }}|{{ $line->line_item_id }}" wire:model.live="selected">
                                                @endcan
                                            </td>
                                            <td class="py-2 pl-8 pr-3 align-top text-gray-700">
                                                <span class="break-words">{{ $line->description !== null && $line->description !== '' ? $line->description : '—' }}</span>
                                                @if ($showAccount)
                                                    <span class="ml-2 text-xs text-gray-400">{{ $line->account_code }} {{ $line->account_name }}</span>
                                                    @if ($line->chosen_account_id && \App\Services\ExpenseReview\RecodingLock::reason($line->source_kind, $line->is_reconciled, $line->transaction_status, $line->has_payments) === null)
                                                        <span class="ml-1 text-xs text-amber-800">→ {{ $line->chosen_account_code }} {{ $line->chosen_account_name }} ({{ __('not in Xero') }})</span>
                                                    @endif
                                                @endif
                                            </td>
                                            @foreach ($cols as $col)
                                                <td @class(['px-3 py-2 align-top', 'text-right tabular-nums text-gray-500' => $col === 'total', 'text-center' => in_array($col, ['reviewed', 'invoice'])])>
                                                    @switch($col)
                                                        @case('total') {{ number_format((float) $line->line_amount, 2) }} @break
                                                        @case('linked')
                                                            {{ $line->linked_contact_name ?: '—' }}
                                                            @if ($billableLocked)
                                                                <p class="text-xs text-amber-800">{{ __('Invoiced in Xero') }}</p>
                                                            @elseif (! empty($line->linked_contact_id))
                                                                <p class="text-xs text-gray-600">{{ __('Linked for billing in Xero') }}</p>
                                                            @endif
                                                            @break
                                                        @case('reviewed')
                                                            <input type="checkbox" class="rounded border-gray-300 text-indigo-600" aria-label="{{ __('Reviewed') }}" @checked((bool) $line->is_reviewed)
                                                                wire:change="toggleReviewed(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), $event.target.checked)">
                                                            @break
                                                        @case('invoice')
                                                            <input type="checkbox" class="rounded border-gray-300 text-indigo-600 disabled:opacity-50" aria-label="{{ __('Invoice') }}" @checked($billableLocked || (bool) $line->needs_invoicing)
                                                                @if ($billableLocked) disabled title="{{ __('This line is already on a sales invoice in Xero.') }}" @endif
                                                                wire:change="toggleNeedsInvoicing(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), $event.target.checked)">
                                                            @break
                                                        @case('invoice_to')
                                                        @case('notes')
                                                            @php $value = $col === 'notes' ? $line->notes : $line->selected_contact_name; @endphp
                                                            @if (! empty($value))
                                                                <div class="max-w-[10rem] truncate text-gray-700" title="{{ $value }}">{{ $value }}</div>
                                                            @elseif (! ($col === 'invoice_to' && $billableLocked))
                                                                <button type="button" class="text-xs text-gray-400 hover:text-indigo-600"
                                                                    wire:click="toggleExpandedLine(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id))">{{ $col === 'notes' ? __('Add note') : __('Choose') }}</button>
                                                            @else
                                                                <span class="text-gray-400">—</span>
                                                            @endif
                                                            @break
                                                    @endswitch
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <div>{{ $purchases->links() }}</div>
            </div>

            @if ($panel)
                @include('livewire.org.partials.purchase-panel')
            @endif
        </div>
    </div>
</div>
