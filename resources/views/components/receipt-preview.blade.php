@props(['organisation', 'document'])

@php $url = route('orgs.documents.file', [$organisation, $document->public_id]); @endphp
<div {{ $attributes->class('overflow-auto rounded-md border border-gray-200 bg-gray-100 p-2') }}>
    @if ($document->mime === 'application/pdf')
        <iframe src="{{ $url }}" title="{{ $document->original_filename }}" class="h-full w-full"></iframe>
    @elseif ($document->derived_path || in_array($document->mime, \App\Models\Document::PREVIEWABLE_MIMES, true))
        <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="{{ $document->original_filename }}" class="mx-auto max-w-full"></a>
    @else
        <p class="p-4 text-sm text-gray-500">{{ __('This file type cannot be previewed yet. Download it to view.') }}</p>
    @endif
</div>
