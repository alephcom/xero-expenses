@props(['title', 'success' => null])

<div class="py-8">
    <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
        <nav class="flex gap-4 overflow-x-auto px-4 sm:px-0 text-sm" aria-label="{{ __('Admin') }}">
            @foreach ([
                'overview' => __('Overview'),
                'organisations' => __('Organisations'),
                'users' => __('Users'),
                'access' => __('Access'),
                'health' => __('Health'),
                'activity' => __('Activity'),
            ] as $name => $label)
                <a href="{{ route('admin.'.$name) }}" wire:navigate
                    @if ($title === $label) aria-current="page" @endif
                    class="whitespace-nowrap border-b-2 pb-1 {{ $title === $label ? 'border-indigo-500 font-medium text-gray-900' : 'border-transparent text-gray-600 hover:text-gray-900' }}">
                    {{ $label }}
                </a>
            @endforeach
        </nav>

        <h2 class="px-4 sm:px-0 font-semibold text-xl text-gray-800">{{ $title }}</h2>

        @if ($success)
            <div class="rounded-md bg-green-50 p-3 text-sm text-green-800" role="status">{{ $success }}</div>
        @endif

        {{ $slot }}
    </div>
</div>
