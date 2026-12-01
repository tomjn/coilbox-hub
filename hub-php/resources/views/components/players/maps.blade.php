{{--
    A player's most played maps and where they started on each (#793), in the
    start areas the map's own page draws. `figures` is PlayerPage::figures.
--}}
@props(['figures', 'workedOut'])
@use('App\Domain\Maps\Js')
@use('App\Domain\Replays\Figures')
@use('App\Domain\Replays\MapTotals')
@use('App\Domain\Replays\ReplayList')
@use('App\Support\Ui')
<section class="flex flex-col gap-6 border-t border-neutral-900 pt-6" aria-labelledby="player-maps">
    <div class="flex flex-col gap-2">
        <h2 id="player-maps" class="text-xl font-semibold tracking-tight">Most played maps</h2>
        <x-replays.worked-out :at="$workedOut" />
        @if ($figures['map_count'] > count($figures['maps']))
            <p class="text-sm text-neutral-400">The {{ count($figures['maps']) }} most played of {{ number_format($figures['map_count']) }} maps.</p>
        @endif
    </div>

    @if ($figures['maps'] === [])
        <x-replays.figures :games="0" />
    @else
        <ul class="grid grid-cols-[repeat(auto-fill,minmax(16rem,1fr))] gap-4">
            @foreach ($figures['maps'] as $row)
                @php
                    $map = $row['map'];
                    $title = $map['title'] ?? $row['name'];
                    $picture = $map['picture'] ?? ReplayList::placeholder($row['name']);
                @endphp
                <li class="flex min-w-0 flex-col gap-3 rounded-md border border-neutral-800 bg-card p-3">
                    <h3 class="text-sm font-medium break-words">@if ($map !== null)<a class="{{ Ui::LINK }}" href="/map/{{ rawurlencode($map['slug']) }}">{{ $title }}</a>@else{{ $title }}@endif</h3>
                    <x-replays.figures :games="$row['replays']">
                        <dl class="grid grid-cols-2 gap-3 text-sm">
                            <div><dt class="text-neutral-400">Games</dt><dd class="text-neutral-100">{{ number_format($row['replays']) }}</dd></div>
                            <div><dt class="text-neutral-400">Won</dt><dd class="text-neutral-100">{{ Figures::rate($row['won'], $row['decided']) }}</dd></div>
                        </dl>
                    </x-replays.figures>

                    <div class="relative mx-auto flex aspect-square w-full items-center justify-center overflow-hidden rounded-md bg-black">
                        {{-- The inner box takes the map's shape, so a marker's percentages land on the picture. --}}
                        <div class="relative max-h-full max-w-full {{ ($map['width'] ?? 1) >= ($map['height'] ?? 1) ? 'w-full' : 'h-full' }}" style="aspect-ratio: {{ $map === null ? '1 / 1' : Js::number($map['width']).' / '.Js::number($map['height']) }}">
                            @if ($picture['from'] === 'placeholder')
                                <x-assets.placeholder :of="$picture" :quiet="true" class="size-full !p-4" />
                            @else
                                <img src="{{ $picture['url'] }}" alt="Minimap of {{ $title }}" loading="lazy" decoding="async" class="absolute inset-0 size-full object-fill">
                            @endif
                            @foreach (array_reverse($row['areas'] ?? []) as $area)
                                <span class="absolute flex h-4 min-w-4 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-white px-1 text-[10px] font-bold leading-none text-neutral-950 shadow-[0_0_0_1.5px_rgba(9,13,22,.9)]" style="left: {{ $area['x'] / $map['width'] * 100 }}%; top: {{ $area['z'] / $map['height'] * 100 }}%" aria-hidden="true">{{ $area['number'] }}</span>
                            @endforeach
                        </div>
                    </div>

                    @if ($row['areas'] === null)
                        <x-replays.figures :games="0">
                            <x-slot:note>{{ "The hub's map catalogue does not have this map, so it has no start areas." }}</x-slot:note>
                        </x-replays.figures>
                    @else
                        <x-replays.figures :games="$row['areas_from']">
                            <ul class="flex flex-col gap-1 text-sm text-neutral-100">
                                @foreach ($row['areas'] as $area)
                                    <li>Start area {{ $area['number'] }}: {{ MapTotals::record($area) }} <span class="text-neutral-400">({{ Figures::replays($area['replays']) }}, {{ round($area['x'] / $map['width'] * 100) }}% across and {{ round($area['z'] / $map['height'] * 100) }}% down)</span></li>
                                @endforeach
                            </ul>
                        </x-replays.figures>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
