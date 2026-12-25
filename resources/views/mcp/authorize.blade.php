@php
    // Already checked by the OAuth server against the URIs this client registered.
    $redirectHost = parse_url((string) $request->query('redirect_uri', $client->redirect_uris[0] ?? ''), PHP_URL_HOST) ?: __('unknown');
    $isLocal = in_array($redirectHost, ['localhost', '127.0.0.1', '[::1]'], true);
    $organisations = $user->organisations()->orderBy('name')->get();
@endphp
<x-guest-layout>
    <h1 class="text-lg font-medium text-gray-900">{{ __('Connect an AI assistant') }}</h1>

    <p class="mt-3 text-sm text-gray-700">
        {{ __('An app calling itself “:name” wants to use :app as you (:email).', ['name' => $client->name, 'app' => config('app.name'), 'email' => $user->email]) }}
    </p>

    <p class="mt-3 text-sm text-gray-700">
        {{ __('You will be sent to:') }} <strong class="break-all">{{ $redirectHost }}</strong>
    </p>

    @if ($isLocal)
        <p class="mt-3 rounded-md bg-amber-50 p-3 text-sm text-amber-900">
            {{ __('This is a program on your own computer. Only continue if you just started connecting it yourself.') }}
        </p>
    @endif

    <x-assistant-plan-notice class="mt-4" />

    <div class="mt-4 border-t border-gray-100 pt-4">
        <h2 class="text-sm font-medium text-gray-900">{{ __('What it can do in your organisations') }}</h2>
        @if ($organisations->isEmpty())
            <p class="mt-2 text-sm text-gray-600">{{ __('You don’t belong to any organisations yet.') }}</p>
        @else
            <ul class="mt-2 space-y-2 text-sm">
                @foreach ($organisations as $organisation)
                    <li>
                        <span class="font-medium text-gray-900">{{ $organisation->name }}:</span>
                        <span class="text-gray-600">{{ $organisation->mcp_access->label() }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
        <p class="mt-3 text-xs text-gray-500">
            {{ __('Organisation admins set these levels, and later changes apply to this connection too. Data the assistant reads is sent to the company that runs it. You can disconnect it from your profile.') }}
        </p>
    </div>

    <div class="mt-6 flex justify-end gap-3">
        <form method="POST" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <x-secondary-button type="submit">{{ __('Cancel') }}</x-secondary-button>
        </form>
        <form method="POST" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <x-primary-button>{{ __('Connect') }}</x-primary-button>
        </form>
    </div>
</x-guest-layout>
