{{ __('Someone has requested an account.') }}

{{ __('Name: :name', ['name' => $accountRequest->name]) }}

{{ __('Email: :email', ['email' => $accountRequest->email]) }}

{{ __('Company: :company', ['company' => $accountRequest->company ?: '—']) }}

{{ __('Message:') }}

{{ $accountRequest->message ?: '—' }}
