{{--
    One replay in the grid (#757): the minimap with the length and format on
    it, then the map, the game and the players. `map` is the catalogue's entry
    for the map, or null when it publishes none. Every mark of the result has
    `data-result` or `data-winner`, which the page's style hides until the
    visitor ticks "Show who won".
--}}
@props(['replay', 'map' => null])
@use('App\Domain\Maps\Js')
@use('App\Domain\Replays\ReplayList')
@use('App\Domain\Replays\ReplayPage')
@php
    $href = '/replays/'.$replay['game_id'];
    $picture = $map['picture'] ?? ReplayList::placeholder($replay['map']);
    $title = $map['title'] ?? $replay['map'];
    $length = ReplayPage::duration($replay['duration']);
    $bots = match ($replay['bots']) { 0 => null, 1 => '1 bot', default => $replay['bots'].' bots' };
    $label = fn (array $side) => $side['number'] === null ? 'No team' : 'Team '.$side['number'];
    $won = collect($replay['sides'])->where('won', true)->map($label)->join(', ', ' and ');
    // Joined here, as Blade would put a space before each comma. Every name is escaped.
    $names = fn (array $side) => collect($side['players'])->map(fn (array $player) => $player['ai']
        ? e($player['name']).' (AI)'
        : '<a class="underline-offset-4 hover:underline active:underline" href="'.e($player['href']).'">'.e($player['name']).'</a>')->join(', ');
    $tag = 'absolute rounded bg-black/75 px-1.5 text-xs tabular-nums text-neutral-100';
@endphp
<article class="group/card flex h-full min-w-0 flex-col overflow-hidden rounded-md border border-neutral-800 bg-card transition-colors focus-within:border-neutral-700 hover:border-neutral-700">
    {{-- The heading is the same link, so this one is not read out or tabbed to. The teams over the minimap repeat the players below. --}}
    <a class="relative flex aspect-[4/3] items-center justify-center overflow-hidden bg-black" href="{{ $href }}" tabindex="-1" aria-hidden="true">
        @if ($picture['from'] === 'placeholder')
            <x-assets.placeholder :of="$picture" :quiet="true" class="size-full !p-2" />
        @else
            <img src="{{ $picture['url'] }}" alt="Minimap of {{ $replay['map'] }}" loading="lazy" decoding="async" class="max-h-full max-w-full object-fill" style="aspect-ratio:{{ Js::number($map['width']) }} / {{ Js::number($map['height']) }}">
        @endif
        <span class="{{ $tag }} left-2 top-2">{{ $length }}</span>
        <span class="{{ $tag }} bottom-2 left-2 py-0.5 text-sm font-semibold">{{ $replay['format'] }}</span>
        @if ($bots !== null)
            <span class="{{ $tag }} bottom-2 right-2">{{ $bots }}</span>
        @endif
        <div class="absolute inset-0 grid grid-cols-2 content-start gap-3 overflow-hidden bg-neutral-950 p-3 text-xs opacity-0 group-focus-within/card:opacity-100 group-hover/card:opacity-100 motion-safe:transition-opacity">
            @foreach ($replay['sides'] as $side)
                <div class="min-w-0 border-l-2 border-neutral-700 pl-2" @if ($side['won']) data-winner @endif>
                    <p class="mb-1 uppercase tracking-wide text-neutral-400">{{ $label($side) }}</p>
                    <ul>
                        @foreach ($side['players'] as $player)
                            <li class="flex min-w-0 justify-between gap-2 py-px"><span class="min-w-0 truncate text-neutral-100">{{ $player['ai'] ? $player['name'].' (AI)' : $player['name'] }}</span>@if ($player['logo'] !== null)<img src="{{ $player['logo']['url'] }}" alt="{{ $player['logo']['name'] }}" title="{{ $player['logo']['name'] }}" width="16" height="16" loading="lazy" decoding="async" class="size-4 shrink-0 bg-black object-contain"/>@elseif ($player['faction'] !== null)<span class="min-w-0 truncate text-neutral-400">{{ $player['faction'] }}</span>@endif</li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
    </a>

    <div class="flex min-w-0 flex-1 flex-col gap-1 p-3">
        <h2 class="min-w-0 break-words text-base font-medium leading-snug"><a class="hover:underline active:underline" href="{{ $href }}">{{ $title }}</a></h2>
        <p class="truncate text-sm text-neutral-400">{{ trim($replay['game'].' '.$replay['game_version']) }}</p>
        <p class="mt-1 line-clamp-2 break-words text-sm text-neutral-300">
            @foreach ($replay['sides'] as $side)
                @if (! $loop->first)
                    <span class="text-neutral-500">vs</span>
                @endif
                <span @if ($side['won']) data-winner @endif>{!! $names($side) !!}</span>
            @endforeach
        </p>
        @if ($won !== '')
            <p data-result class="text-xs text-amber-400">{{ $won }} won</p>
        @else
            <p data-result class="text-xs text-neutral-400">No winner</p>
        @endif
        <ul class="mt-auto flex flex-wrap items-center gap-x-2 gap-y-1 pt-1 text-xs text-neutral-400">
            <li><x-ui.date-time :value="$replay['started_at']" /></li>
            <li class="sr-only">Length {{ $length }}, {{ $replay['format'] }}{{ $bots === null ? '' : ', '.$bots }}</li>
            @if ($replay['analysis'])
                <li class="rounded border border-neutral-700 px-1.5 text-neutral-200">Analysis</li>
            @endif
            @if ($replay['track'])
                <li class="rounded border border-neutral-700 px-1.5 text-neutral-200">Track</li>
            @endif
            @if ($replay['stats'])
                <li class="rounded border border-neutral-700 px-1.5 text-neutral-200">Stats</li>
            @endif
        </ul>
    </div>
</article>
