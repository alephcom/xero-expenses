<div>
    <header class="bg-white shadow">
        <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8 flex flex-col gap-4 sm:flex-row sm:justify-between sm:items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Email receipts') }} — {{ $organisation->name }}</h2>
            <a href="{{ route('orgs.documents', $organisation) }}" wire:navigate class="inline-flex justify-center items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50">
                {{ __('Documents') }}
            </a>
        </div>
    </header>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            @unless ($configured)
                <p class="rounded-md bg-amber-50 p-4 text-sm text-amber-900">{{ __('Email intake is not set up: INBOUND_EMAIL_DOMAIN and INBOUND_EMAIL_SECRET are needed.') }}</p>
            @endunless

            <section class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 space-y-3">
                <h3 class="font-semibold text-gray-900">{{ __('Forwarding address') }}</h3>
                @if ($address && $configured)
                    <p class="font-mono text-sm break-all select-all">{{ $address->address() }}</p>
                    <p class="text-xs text-gray-500">{{ __('Forward receipts here. Anyone with the address can send to it, but only allowed senders are read automatically.') }}</p>
                    <x-secondary-button wire:click="newAddress" wire:confirm="{{ __('The current address will stop working. Continue?') }}">{{ __('Replace address') }}</x-secondary-button>
                @elseif ($configured)
                    <x-primary-button type="button" wire:click="newAddress">{{ __('Create address') }}</x-primary-button>
                @endif
            </section>

            <section class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 space-y-3">
                <h3 class="font-semibold text-gray-900">{{ __('Allowed senders') }}</h3>
                <p class="text-xs text-gray-500">{{ __('Members can always send from their sign-in email. Add other addresses or whole domains here. Mail must also pass the sender’s DMARC or SPF check.') }}</p>
                <form wire:submit="addSender" class="flex flex-col gap-2 sm:flex-row">
                    <label for="sender" class="sr-only">{{ __('Email address or domain') }}</label>
                    <x-text-input id="sender" wire:model="sender" class="w-full sm:max-w-sm" placeholder="name@example.com" />
                    <x-primary-button>{{ __('Add') }}</x-primary-button>
                </form>
                <x-input-error :messages="$errors->get('sender')" />
                <ul class="divide-y divide-gray-100">
                    @foreach ($senders as $allowed)
                        <li class="py-2 flex justify-between gap-4 text-sm" wire:key="sender-{{ $allowed->id }}">
                            <span class="break-all">{{ $allowed->value }}</span>
                            <button type="button" class="underline" wire:click="removeSender({{ $allowed->id }})">{{ __('Remove') }}</button>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="bg-white shadow-sm sm:rounded-lg">
                <h3 class="font-semibold text-gray-900 p-4 sm:px-6">{{ __('Received messages') }}</h3>
                @if ($emails->isEmpty())
                    <p class="px-4 pb-6 sm:px-6 text-sm text-gray-500">{{ __('Nothing received yet.') }}</p>
                @else
                    <ul class="divide-y divide-gray-100">
                        @foreach ($emails as $email)
                            <li class="px-4 py-3 sm:px-6 space-y-1" wire:key="email-{{ $email->id }}">
                                <p class="font-medium text-gray-900 break-all">{{ $email->subject ?? __('(no subject yet)') }}</p>
                                <p class="text-xs text-gray-500 break-all">
                                    <span @class(['font-semibold', 'text-red-700' => $email->status === 'failed', 'text-amber-700' => in_array($email->status, ['held', 'needs_attention'], true), 'text-green-700' => $email->status === 'processed'])>{{ $email->statusLabel() }}</span> ·
                                    {{ $email->header_from ?? $email->envelope_from }} ·
                                    {{ $email->created_at->timezone(config('app.timezone'))->toDayDateTimeString() }}
                                </p>
                                @if ($email->isStuckWaiting())
                                    <p class="text-sm text-amber-700">{{ __('Still waiting after a day. Check that the documents queue worker is running.') }}</p>
                                @endif
                                @if ($email->reason)
                                    <p class="text-sm text-gray-700">{{ $email->reason }}</p>
                                @endif
                                @if ($email->parts->isNotEmpty())
                                    <ul class="text-xs text-gray-600">
                                        @foreach ($email->parts as $part)
                                            <li class="break-all">
                                                {{ $part->name }}@if ($part->reason): {{ $part->reason }}@endif
                                                @if ($part->document)
                                                    <a class="underline" href="{{ route('orgs.documents.show', [$organisation, $part->document->public_id]) }}" wire:navigate>{{ __('View') }}</a>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                                <p class="flex gap-4 text-sm">
                                    <button type="button" class="underline" wire:click="toggle({{ $email->id }})">{{ $openId === $email->id ? __('Hide text') : __('Show text') }}</button>
                                    @if ($email->status === 'held')
                                        <button type="button" class="underline" wire:click="accept({{ $email->id }})" wire:confirm="{{ __('Read this message and its attachments?') }}">{{ __('Accept') }}</button>
                                    @elseif ($email->status === 'failed' || $email->isStuckWaiting())
                                        <button type="button" class="underline" wire:click="retry({{ $email->id }})">{{ __('Retry') }}</button>
                                    @endif
                                    @if (in_array($email->status, \App\Models\InboundEmail::ATTENTION_STATUSES, true))
                                        <button type="button" class="underline text-red-700" wire:click="discard({{ $email->id }})" wire:confirm="{{ __('Discard this message and delete its content?') }}">{{ __('Discard') }}</button>
                                    @endif
                                </p>
                                @if ($openId === $email->id)
                                    <pre class="whitespace-pre-wrap break-all rounded-md bg-gray-50 p-3 text-xs text-gray-700 max-h-96 overflow-auto">{{ $openText ?: __('No text.') }}</pre>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    <div class="p-4">{{ $emails->links() }}</div>
                @endif
            </section>
        </div>
    </div>
</div>
