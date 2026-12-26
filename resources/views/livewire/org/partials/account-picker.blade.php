@php
    $lockReason = \App\Services\ExpenseReview\RecodingLock::reason($line->source_kind, $line->is_reconciled, $line->transaction_status, $line->has_payments);
    $current = trim($line->account_code.' '.$line->account_name) ?: '—';
    $selected = $line->chosen_account_id ?: $line->account_id;
    $suggestion = $lockReason === null
        ? app(\App\Queries\ExpenseReview\AccountSuggestionQuery::class)->forSupplier($this->organisation->id, $line->parent_contact_id, $line->parent_transaction_id)
        : null;
    $isListed = $accountChoices->contains(fn ($a) => strcasecmp($a->xero_account_id, (string) $selected) === 0);
@endphp
<div class="space-y-1">
    <p class="text-xs text-gray-500">{{ __('Account in Xero') }}: {{ $current }}</p>
    @if ($lockReason !== null)
        <p class="text-xs text-gray-600">{{ $lockReason }}</p>
    @elseif (auth()->user()->can('updateReviews', $this->organisation))
        <select id="account-{{ $line->id }}" aria-label="{{ __('Account') }}" class="block w-full border-gray-300 rounded-md shadow-sm text-sm"
            wire:key="account-{{ $line->id }}-{{ $selected }}"
            wire:change="updateAccount(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), $event.target.value)">
            @unless ($isListed)
                <option value="" selected>{{ $current }}</option>
            @endunless
            @foreach ($accountChoices as $account)
                <option value="{{ $account->xero_account_id }}" @selected(strcasecmp($account->xero_account_id, (string) $selected) === 0)>{{ trim($account->code.' '.$account->name) }}</option>
            @endforeach
        </select>
        @if ($suggestion !== null && strcasecmp($suggestion['account_id'], (string) $selected) !== 0)
            <p class="text-xs text-gray-600">
                {{ __('Suggested') }}: <span class="font-medium">{{ trim($suggestion['code'].' '.$suggestion['name']) }}</span>
                ({{ __(':uses of :total other lines from this supplier', ['uses' => $suggestion['uses'], 'total' => $suggestion['total']]) }})
                <button type="button" class="ml-1 font-semibold text-indigo-600"
                    wire:click="updateAccount(@js($line->source_kind), @js($line->parent_transaction_id), @js($line->line_item_id), @js($suggestion['account_id']))">{{ __('Use') }}</button>
            </p>
        @endif
        @if ($line->chosen_account_id)
            <p class="text-xs text-amber-800">{{ __('Saved here only. Xero has not been changed.') }}</p>
        @endif
    @endif
</div>
