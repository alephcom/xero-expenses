<div class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 text-sm space-y-3">
    <p class="font-semibold">{{ __('Xero') }}</p>

    @if ($problem)
        <p class="rounded-md bg-red-50 p-3 text-red-800" role="alert">{{ $problem }}</p>
    @endif

    @if ($publication?->status === 'pending')
        <p role="status" wire:poll.3s>{{ __('Attaching to Xero…') }}</p>
    @elseif ($publication?->status === 'done')
        <p class="text-green-800" role="status">
            {{ __('Attached to Xero') }}
            @if ($target)
                · {{ $target->source_kind === 'bill' ? __('Bill') : __('Spend money') }}
                {{ $target->occurred_on->toDateString() }} · {{ number_format((float) $target->total, 2) }} {{ $target->currency_code }}
            @endif
        </p>
        <p class="text-gray-500 break-all">{{ $publication->attachment_filename }}</p>
        @php($xeroUrl = app(\App\Services\Xero\XeroWebTransactionUrl::class)->forLine($organisation->xero_short_code, $publication->target_kind, $publication->xero_transaction_id))
        @if ($xeroUrl)
            <a class="underline" href="{{ $xeroUrl }}" target="_blank" rel="noopener">{{ __('Open in Xero') }}</a>
        @endif
    @else
        @if ($publication?->error)
            <p class="rounded-md bg-red-50 p-3 text-red-800" role="alert">{{ $publication->error }}</p>
        @endif

        @if ($document->document_date === null || $document->total === null)
            <p class="text-gray-500">{{ __('Save a date and a total to look for a match.') }}</p>
        @elseif (in_array($document->kind, ['credit_note', 'statement'], true))
            <p class="text-gray-500">{{ __('Credit notes and statements are handled in Xero by hand.') }}</p>
        @else
            @if ($result->likely->isEmpty())
                <p class="text-gray-500">{{ __('No matching transaction yet. Only what your last syncs brought in from Xero is searched.') }}</p>
            @endif
            @if ($document->status !== 'ready' && ($result->likely->isNotEmpty() || $result->others->isNotEmpty()))
                <p class="text-amber-900">{{ __('Mark the document as ready to attach it.') }}</p>
            @endif

            @foreach ([[__('Likely matches'), $result->likely], [__('Other possibilities: check carefully'), $result->others]] as [$heading, $candidates])
                @if ($candidates->isNotEmpty())
                    <p class="text-gray-500">{{ $heading }}</p>
                    @foreach ($candidates as $candidate)
                        @php($t = $candidate->transaction)
                        @php($summary = $t->occurred_on->toDateString().' · '.number_format((float) $t->total, 2).' '.$t->currency_code)
                        <div class="rounded-md border border-gray-200 p-3 space-y-1" wire:key="match-{{ $t->xero_transaction_id }}">
                            @if ($candidate === $result->suggested)
                                <p class="font-semibold text-green-800">{{ __('Suggested') }}</p>
                            @endif
                            <p class="font-medium break-words">{{ $candidate->contactName ?? __('No contact') }}</p>
                            <p>{{ $t->source_kind === 'bill' ? __('Bill') : __('Spend money') }} · {{ $summary }}</p>
                            @if ($t->reference)
                                <p class="text-gray-500 break-all">{{ $t->reference }}</p>
                            @endif
                            <p class="text-gray-500">{{ $candidate->reasons === [] ? __('Near date only') : implode(', ', $candidate->reasons) }}</p>
                            @if (in_array($t->xero_transaction_id, $taken, true))
                                <p class="text-amber-900">{{ __('Another document here is already attached to this one.') }}</p>
                            @elseif ($t->has_attachments)
                                <p class="text-amber-900">{{ __('This already has an attachment in Xero.') }}</p>
                            @endif
                            @if ($canAttach)
                                <x-secondary-button type="button" wire:click="attach('{{ $t->xero_transaction_id }}')" wire:loading.attr="disabled"
                                    wire:confirm="{{ __('Attach this file in Xero to :transaction? It cannot be removed from here.', ['transaction' => $summary]) }}">
                                    {{ __('Attach') }}
                                </x-secondary-button>
                            @endif
                        </div>
                    @endforeach
                @endif
            @endforeach
        @endif
    @endif
</div>
