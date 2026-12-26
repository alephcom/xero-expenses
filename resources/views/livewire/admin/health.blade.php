<x-admin-page :title="__('Health')" :success="$successMessage">
    <x-input-error :messages="$errors->get('health')" />

    <x-admin-card :title="__('Queue')">
        <p class="text-sm text-gray-700">
            {{ trans_choice(':count job waiting|:count jobs waiting', $waitingJobs) }}@if ($oldestWaiting), {{ __('the oldest queued :when', ['when' => $oldestWaiting->diffForHumans()]) }}@endif.
        </p>
        @if ($sentryUrl)
            <p class="text-sm"><a href="{{ $sentryUrl }}" target="_blank" rel="noopener" class="text-indigo-600 underline">{{ __('Open error tracking') }}</a></p>
        @endif
    </x-admin-card>

    <x-admin-card :title="__('Xero connections to reconnect')">
        <ul class="text-sm text-gray-700 space-y-1">
            @forelse ($connections as $connection)
                <li>{{ $organisationNames[$connection->organisation_id] ?? '' }} · {{ $connection->reauthorization_required_at->diffForHumans() }}</li>
            @empty
                <li class="text-gray-500">{{ __('None.') }}</li>
            @endforelse
        </ul>
    </x-admin-card>

    <x-admin-card :title="__('Failed syncs')">
        <ul class="divide-y divide-gray-100 text-sm">
            @forelse ($syncs as $run)
                <li wire:key="sync-{{ $run->id }}" class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 py-2">
                    <span class="text-gray-700 break-words">{{ $organisationNames[$run->organisation_id] ?? '' }} · {{ $run->updated_at->diffForHumans() }} · {{ $run->error_message }}</span>
                    <x-secondary-button wire:click="retrySync({{ $run->id }})">{{ __('Sync again') }}</x-secondary-button>
                </li>
            @empty
                <li class="text-gray-500">{{ __('None.') }}</li>
            @endforelse
        </ul>
    </x-admin-card>

    <x-admin-card :title="__('Failed inbound emails')">
        <ul class="divide-y divide-gray-100 text-sm">
            @forelse ($emails as $email)
                <li wire:key="email-{{ $email->id }}" class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 py-2">
                    <span class="text-gray-700 break-words">{{ $organisationNames[$email->organisation_id] ?? '' }} · #{{ $email->id }} · {{ $email->updated_at->diffForHumans() }} · {{ $email->reason }}</span>
                    <x-secondary-button wire:click="retryEmail({{ $email->id }})">{{ __('Retry') }}</x-secondary-button>
                </li>
            @empty
                <li class="text-gray-500">{{ __('None.') }}</li>
            @endforelse
        </ul>
    </x-admin-card>

    <x-admin-card :title="__('Documents that could not be read')">
        <ul class="divide-y divide-gray-100 text-sm">
            @forelse ($documents as $document)
                <li wire:key="document-{{ $document->id }}" class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 py-2">
                    <span class="text-gray-700 break-words">{{ $organisationNames[$document->organisation_id] ?? '' }} · #{{ $document->id }} · {{ $document->updated_at->diffForHumans() }} · {{ $document->failure_message }}</span>
                    <x-secondary-button wire:click="retryDocument({{ $document->id }})">{{ __('Retry') }}</x-secondary-button>
                </li>
            @empty
                <li class="text-gray-500">{{ __('None.') }}</li>
            @endforelse
        </ul>
    </x-admin-card>

    <x-admin-card :title="__('Changes not sent to Xero')">
        <p class="text-sm text-gray-600">{{ __('Members see the details, and retry, on their own pages.') }}</p>
        <ul class="text-sm text-gray-700 space-y-1">
            @foreach ($attachFailures as $organisationId => $total)
                <li>{{ $organisationNames[$organisationId] ?? '' }}: {{ trans_choice(':count attachment|:count attachments', $total) }}</li>
            @endforeach
            @foreach ($pushFailures as $organisationId => $total)
                <li>{{ $organisationNames[$organisationId] ?? '' }}: {{ trans_choice(':count line change|:count line changes', $total) }}</li>
            @endforeach
            @if ($attachFailures->isEmpty() && $pushFailures->isEmpty())
                <li class="text-gray-500">{{ __('None.') }}</li>
            @endif
        </ul>
    </x-admin-card>

    <x-admin-card :title="__('Failed background jobs')">
        <ul class="divide-y divide-gray-100 text-sm">
            @forelse ($failedJobs as $job)
                <li wire:key="job-{{ $job['uuid'] }}" class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 py-2">
                    <span class="text-gray-700 break-words">{{ $job['name'] }} · {{ $job['exception'] }} · {{ $job['failed_at'] }}</span>
                    <span class="flex gap-2">
                        @if ($job['replayable'])
                            <x-secondary-button wire:click="retryJob('{{ $job['uuid'] }}')">{{ __('Retry') }}</x-secondary-button>
                        @endif
                        <x-secondary-button wire:click="forgetJob('{{ $job['uuid'] }}')" wire:confirm="{{ __('Delete this failed job?') }}">{{ __('Delete') }}</x-secondary-button>
                    </span>
                </li>
            @empty
                <li class="text-gray-500">{{ __('None.') }}</li>
            @endforelse
        </ul>
    </x-admin-card>
</x-admin-page>
