@props(['title' => null])

<section {{ $attributes->merge(['class' => 'bg-white shadow-sm sm:rounded-lg p-6 space-y-4']) }}>
    @if ($title)
        <h3 class="text-lg font-medium text-gray-900">{{ $title }}</h3>
    @endif
    {{ $slot }}
</section>
