{{-- A lobby server's icon, or the first letter of its name where it has none. The name is always written beside it. --}}
@props(['url', 'name'])
@if ($url !== null)
    <img src="{{ $url }}" alt="" {{ $attributes->class('shrink-0 rounded-md object-contain') }}>
@else
    <span aria-hidden="true" {{ $attributes->class('flex shrink-0 items-center justify-center rounded-md border border-neutral-800 bg-neutral-900 text-lg font-semibold uppercase text-neutral-400') }}>{{ mb_substr($name, 0, 1) }}</span>
@endif
