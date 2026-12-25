{{-- Xero bans training AI models on API data. The app can't check a user's plan, so say it wherever one is connected. --}}
<p {{ $attributes->merge(['class' => 'rounded-md bg-amber-50 p-3 text-sm text-amber-900']) }}>
    {{ __('Only use this with a Claude Team plan that is set not to train on your data. Xero does not allow its data to be used to train AI models.') }}
</p>
