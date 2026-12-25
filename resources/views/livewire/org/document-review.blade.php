<div>
    <header class="bg-white shadow">
        <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8 flex flex-col gap-4 sm:flex-row sm:justify-between sm:items-center">
            <h2 class="font-semibold text-xl text-gray-800 leading-tight break-all">{{ $document->original_filename }}</h2>
            <a href="{{ route('orgs.documents', $organisation) }}" wire:navigate class="inline-flex justify-center items-center px-4 py-2 bg-white border border-gray-300 rounded-md font-semibold text-xs text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50">
                {{ __('All documents') }}
            </a>
        </div>
    </header>

    <div class="py-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 grid gap-6 lg:grid-cols-3">
            @php($fileUrl = route('orgs.documents.file', [$organisation, $document->public_id]))
            <div class="lg:col-span-2 bg-white shadow-sm sm:rounded-lg p-2">
                @if ($document->mime === 'application/pdf')
                    <iframe src="{{ $fileUrl }}" title="{{ $document->original_filename }}" class="w-full h-[75vh]"></iframe>
                @elseif (in_array($document->mime, \App\Models\Document::PREVIEWABLE_MIMES, true))
                    <img src="{{ $fileUrl }}" alt="{{ $document->original_filename }}" class="max-w-full mx-auto">
                @else
                    <p class="p-4 text-sm text-gray-500">{{ __('This file type cannot be previewed yet. Download it to view.') }}</p>
                @endif
            </div>
            <div class="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 self-start text-sm space-y-2">
                <p><span class="text-gray-500">{{ __('Added') }}:</span> {{ $document->created_at->timezone(config('app.timezone'))->toDayDateTimeString() }}</p>
                <p><span class="text-gray-500">{{ __('Added by') }}:</span> {{ $document->uploader?->name ?? '—' }}</p>
                <p><span class="text-gray-500">{{ __('Size') }}:</span> {{ \Illuminate\Support\Number::fileSize($document->size, precision: 1) }}</p>
                <p class="pt-2 flex flex-wrap gap-4">
                    <a class="underline" href="{{ $fileUrl }}" target="_blank" rel="noopener">{{ __('Open') }}</a>
                    <a class="underline" href="{{ $fileUrl }}?download=1">{{ __('Download') }}</a>
                </p>
            </div>
        </div>
    </div>
</div>
