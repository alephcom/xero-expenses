<x-admin-page :title="__('Overview')">
    <dl class="grid grid-cols-2 lg:grid-cols-4 gap-4 px-4 sm:px-0">
        @foreach ($stats as $label => $value)
            <div class="bg-white shadow-sm rounded-lg p-4">
                <dt class="text-sm text-gray-600">{{ $label }}</dt>
                <dd class="mt-1 text-2xl font-semibold text-gray-900">{{ number_format($value) }}</dd>
            </div>
        @endforeach
    </dl>

    <x-admin-card>
        <p class="text-sm text-gray-700">
            {{ $openSignup ? __('Open sign-up is on: anyone with a Xero login can create an account.') : __('Open sign-up is off: new accounts need an invitation.') }}
            <a href="{{ route('admin.access') }}" wire:navigate class="text-indigo-600 underline">{{ __('Change') }}</a>
        </p>
    </x-admin-card>
</x-admin-page>
