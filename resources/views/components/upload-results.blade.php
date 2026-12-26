@props(['organisation', 'results', 'errors'])

@if ($errors->has('files') || $errors->has('files.*'))
    <div class="rounded-md bg-red-50 p-4 text-sm text-red-800" role="alert">
        <x-input-error :messages="$errors->get('files')" />
        <x-input-error :messages="\Illuminate\Support\Arr::flatten($errors->get('files.*'))" />
    </div>
@endif
@if ($results)
    <ul class="bg-white shadow-sm sm:rounded-lg divide-y divide-gray-100" role="status">
        @foreach ($results as $result)
            <li class="px-4 py-3 text-sm">
                <span class="font-medium break-all">{{ $result['name'] }}</span>:
                <span @class(['text-green-700' => $result['outcome'] === 'stored', 'text-amber-700' => $result['outcome'] === 'duplicate', 'text-red-700' => $result['outcome'] === 'failed'])>{{ $result['message'] }}</span>
                @if ($result['id'])
                    <a class="underline" href="{{ route('orgs.documents.show', [$organisation, $result['id']]) }}" wire:navigate>{{ __('View') }}</a>
                @endif
            </li>
        @endforeach
    </ul>
@endif
