@php
    $first = $panel['lines']->first();
    $transaction = $panel['transaction'];
    $total = $transaction?->total ?? $panel['lines']->sum(fn ($line) => (float) $line->line_amount);
    $xeroUrl = $xeroWebTransactionUrl->forLine($organisation->xero_short_code, $panel['sourceKind'], $panel['transactionId']);
    $current = $panel['current'];
@endphp
<aside class="fixed inset-0 z-40 overflow-y-auto bg-white p-4 text-sm lg:static lg:z-auto lg:w-[26rem] lg:shrink-0 lg:overflow-visible lg:rounded-lg lg:border lg:border-gray-200 lg:p-5 lg:shadow-lg space-y-4"
    aria-label="{{ __('Purchase details') }}" wire:key="panel-{{ $panel['sourceKind'] }}-{{ $panel['transactionId'] }}" x-on:keydown.escape="$wire.closePanel()">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="text-base font-semibold break-words">{{ $first->parent_contact_name ?? __('No contact') }} · {{ number_format((float) $total, 2) }} {{ $first->currency_code }}</p>
            <p class="text-gray-500 break-words">
                {{ $panel['sourceKind'] === 'bill' ? __('Bill') : __('Spend money') }} · {{ \Illuminate\Support\Carbon::parse($first->occurred_on)->toFormattedDateString() }}
                @if ($first->parent_reference) · {{ $first->parent_reference }} @endif
            </p>
            @if ($xeroUrl)
                <a class="text-xs font-semibold text-indigo-600" href="{{ $xeroUrl }}" target="_blank" rel="noopener noreferrer">{{ __('Open in Xero') }} ↗</a>
            @endif
        </div>
        <button type="button" wire:click="closePanel" class="px-2 text-2xl leading-none text-gray-400 hover:text-gray-700" aria-label="{{ __('Close') }}">×</button>
    </div>

    @can('updateReviews', $organisation)
        @php $args = \Illuminate\Support\Js::from($panel['sourceKind']).', '.\Illuminate\Support\Js::from($panel['transactionId']); @endphp
        <fieldset class="space-y-1 text-gray-700">
            <legend class="sr-only">{{ __('Receipt not needed') }}</legend>
            <label class="flex items-start gap-2 cursor-pointer" wire:key="exempt-purchase-{{ $panel['transactionId'] }}">
                <input type="checkbox" class="mt-0.5 rounded border-gray-300 text-indigo-600" @checked($first->purchase_exemption_id !== null)
                    wire:change="setPurchaseReceiptNotNeeded({{ $args }}, $event.target.checked)">
                <span>{{ __('This purchase needs no receipt') }}</span>
            </label>
            @if ($first->parent_contact_id !== null)
                <label class="flex items-start gap-2 cursor-pointer" wire:key="exempt-supplier-{{ $panel['transactionId'] }}">
                    <input type="checkbox" class="mt-0.5 rounded border-gray-300 text-indigo-600" @checked($first->supplier_exemption_id !== null)
                        wire:change="setSupplierReceiptNotNeeded({{ $args }}, $event.target.checked)">
                    <span class="break-words">{{ __(':supplier never needs receipts', ['supplier' => $first->parent_contact_name ?? __('This supplier')]) }}</span>
                </label>
            @endif
        </fieldset>
    @endcan

    <x-upload-results :organisation="$organisation" :results="$results" :errors="$errors" />

    @foreach ($panel['attached'] as $document)
        <div class="rounded-md border border-green-200 bg-green-50 p-3" wire:key="attached-{{ $document->id }}">
            <p class="font-medium text-green-800">{{ __('Attached to Xero') }}</p>
            <a class="underline break-all" href="{{ route('orgs.documents.show', [$organisation, $document->public_id]) }}" wire:navigate>{{ $document->original_filename }}</a>
            <x-receipt-preview :organisation="$organisation" :document="$document" class="mt-2 h-64" />
        </div>
    @endforeach

    @if ($current)
        @if ($panel['status'] === 'match' && $panel['otherMatches']->isNotEmpty())
            <p class="text-gray-500">
                {{ __('Also looks like this purchase:') }}
                @foreach ($panel['otherMatches'] as $other)
                    <button type="button" class="underline break-all" wire:click="chooseDocument('{{ $other->public_id }}')">{{ $other->original_filename }}</button>
                @endforeach
            </p>
        @endif
        <livewire:org.document-review :organisation="$organisation" :document="$current->public_id" :target="$panel['transactionId']"
            :key="'review-'.$current->public_id.'-'.$panel['transactionId']" />
    @elseif (auth()->user()->can('manageDocuments', $organisation))
        @if ($panel['status'] === 'xero')
            <p class="rounded-md bg-blue-50 p-3 text-blue-900">{{ __('This purchase already has a file in Xero. It cannot be previewed here.') }}</p>
        @endif
        <div class="rounded-lg border-2 border-dashed border-gray-300 p-6 text-center space-y-3"
            x-data="{ over: false }" x-on:dragover.prevent="over = true" x-on:dragleave="over = false"
            x-on:drop.prevent="over = false; if ($event.dataTransfer.files.length) $wire.upload('purchaseFile', $event.dataTransfer.files[0], () => $wire.uploadForPurchase())"
            :class="over && 'border-indigo-500 bg-indigo-50'">
            <p class="font-medium">{{ match (true) { $panel['status'] === 'not_needed' => __('No receipt needed'), $panel['attached']->isEmpty() && $panel['status'] !== 'xero' => __('No receipt yet'), default => __('Add another receipt') } }}</p>
            <p class="text-gray-500">{{ __('Drop a file here or take a photo') }}</p>
            <label class="inline-flex cursor-pointer items-center px-4 py-2 bg-gray-800 rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700 focus-within:ring-2 focus-within:ring-indigo-500">
                <span wire:loading.remove wire:target="purchaseFile, uploadForPurchase">{{ __('Add receipt') }}</span>
                <span wire:loading wire:target="purchaseFile, uploadForPurchase" role="status">{{ __('Uploading…') }}</span>
                <input type="file" class="sr-only" wire:model="purchaseFile" x-on:livewire-upload-finish="$wire.uploadForPurchase()" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,.heic,.heif">
            </label>
            @if ($panel['choices']->isNotEmpty())
                <details class="text-left">
                    <summary class="cursor-pointer text-center text-xs font-semibold text-indigo-600">{{ __('Choose from unmatched receipts') }}</summary>
                    <ul class="mt-2 max-h-48 overflow-auto divide-y divide-gray-100 rounded-md border border-gray-200">
                        @foreach ($panel['choices'] as $choice)
                            <li wire:key="choice-{{ $choice->id }}">
                                <button type="button" class="block w-full px-3 py-2 text-left hover:bg-indigo-50 break-all" wire:click="chooseDocument('{{ $choice->public_id }}')">
                                    {{ $choice->supplier_name ?: $choice->original_filename }}
                                    @if ($choice->total !== null) · {{ \App\Services\Documents\DocumentFields::display($choice->total) }} {{ $choice->currency_code }} @endif
                                </button>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </div>
    @endif

    <div class="space-y-2 border-t border-gray-200 pt-3">
        <p class="font-semibold">{{ __('Lines') }}</p>
        @foreach ($panel['lines'] as $line)
            @include('livewire.org.partials.line-editor', ['line' => $line])
        @endforeach
    </div>
</aside>
