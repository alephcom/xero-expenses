@props(['status'])

@php
    [$label, $colour] = match ($status) {
        'attached' => ['📎 '.__('Attached'), 'bg-green-100 text-green-800'],
        'attaching' => [__('Attaching…'), 'bg-blue-50 text-blue-800'],
        'failed' => [__('Attaching failed'), 'bg-red-50 text-red-800'],
        'match' => [__('Match found'), 'bg-amber-100 text-amber-900'],
        'xero' => [__('File in Xero'), 'bg-blue-50 text-blue-800'],
        'not_needed' => [__('Not needed'), 'bg-gray-50 text-gray-500 ring-1 ring-inset ring-gray-200'],
        default => [__('Missing'), 'bg-gray-100 text-gray-600'],
    };
@endphp

<span {{ $attributes->class(['inline-block whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-medium', $colour]) }}>{{ $label }}</span>
