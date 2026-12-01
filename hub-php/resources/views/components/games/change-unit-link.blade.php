{{-- A unit's buildpic, name and id, linking to its page, ChangesView.tsx
     UnitLink. A unit with no full name shows its id once. --}}
@props(['game', 'unit', 'picture' => null])
@use('App\Domain\Games\Js')
<a href="/games/{{ $game }}/units/{{ Js::encodeURIComponent($unit['unit_name']) }}" class="group flex min-w-0 items-center gap-2 py-1 text-sm text-neutral-100">
    @if ($picture && $picture['from'] !== 'placeholder')
        <img src="{{ $picture['url'] }}" alt="" width="32" height="32" loading="lazy" decoding="async" class="size-8 shrink-0 rounded-sm object-contain"/>
    @else
        <span aria-hidden="true" class="size-8 shrink-0 rounded-sm border border-dashed border-neutral-800"></span>
    @endif
    <span class="min-w-0 break-words underline-offset-4 group-hover:underline group-active:underline">{{ $unit['full_name'] ?? $unit['unit_name'] }}</span>
    @if (($unit['full_name'] ?? null) !== null)
        <span class="ml-auto shrink-0 font-mono text-sm text-neutral-400">{{ $unit['unit_name'] }}</span>
    @endif
</a>
