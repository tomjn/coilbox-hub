{{--
    One block of figures from shared replays (#796). `games` is the number of
    replays behind them, and `listed` the listed replays when they come from
    analyses. With no games it says "No data" instead of the slot. The `note`
    slot follows the "From …" line. The rule is in App\Domain\Replays\Figures.
--}}
@props(['games', 'listed' => null, 'title' => null, 'note' => null])
@use('App\Domain\Replays\Figures')
<div {{ $attributes->class('flex min-w-0 flex-col gap-2') }}>
    @if ($title !== null)
        <h3 class="text-sm font-medium">{{ $title }}</h3>
    @endif
    @if ($games > 0)
        {{ $slot }}
    @else
        <p class="text-sm text-neutral-100">{{ Figures::NONE }}</p>
    @endif
    @if ($games > 0 || filled($note))
        <p class="text-sm text-pretty text-neutral-400">@if ($games > 0){{ Figures::from($games, $listed) }}@endif {{ $note }}</p>
    @endif
</div>
