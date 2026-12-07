{{--
    ReplayMapCard. Its heat mode is the minimap with one heat layer, the start
    boxes and the start positions on it, in Coilbox's layer order. `card` is
    ReplayPage's map card, or MapTotals' on a map's page, and `heat` the layer
    shown. Each layer is a link that keeps the rest of the address, so it works
    without JavaScript. A start with a `number` is drawn as a numbered marker.

    With a track, `resources/js/replays/units.ts` adds the units mode
    (ReplayMapUnits): the units moving over the minimap with a timeline. Its
    switch and controls stay hidden until the script shows them.
--}}
@props(['card', 'title', 'heat', 'base', 'heading' => null, 'tag' => 'h2', 'anchor' => '', 'href' => null])
@use('App\Domain\Maps\Js')
@use('App\Domain\Replays\HeatPicture')
@php
    $map = $card['map'];
    $picture = $card['picture'];
    $ratio = $map === null ? '1 / 1' : Js::number($map['width']).' / '.Js::number($map['height']);
    $layer = $heat === null ? null : $card['layers'][$heat];
    $gradient = $layer === null ? '' : implode(', ', array_map(fn ($c, $i) => $c.' '.round($i / (count($layer['ramp']) - 1) * 100).'%', $layer['ramp'], array_keys($layer['ramp'])));
    $layerHref = fn (string $key) => $base.'?'.http_build_query(array_merge(request()->query(), ['heat' => $key])).$anchor;
    $startsLabel = $card['starts_label'] ?? "Start positions, in each player's colour";
    $shown = array_keys(array_filter([
        $layer['label'] ?? '' => $layer !== null,
        'Start boxes' => $card['boxes'] !== [],
        $startsLabel => $card['starts'] !== [],
    ]));
    $track = $card['track'] ?? null;
    $control = 'inline-flex min-h-9 items-center justify-center gap-1.5 rounded-md border border-neutral-700 px-3 text-sm text-neutral-200 transition-colors hover:border-neutral-500 active:border-neutral-400';
    // The units key's entries that follow a switch (#952). See the key below.
    $withShapes = 'flex items-center gap-1.5 [[data-replay-units]:has([data-icons-switch]:not(:checked))_&]:hidden [[data-footprints]_&]:hidden';
    $withFootprints = 'hidden items-center gap-1.5 [[data-replay-units]:has([data-icons-switch]:not(:checked))_&]:flex [[data-footprints]_&]:flex';
    $withShots = 'flex items-center gap-1.5 [[data-replay-units]:has([data-effects]:not(:checked))_&]:hidden';
@endphp
<section class="flex min-w-0 flex-col gap-2" aria-labelledby="replay-map"
    @if ($track !== null) data-replay-units data-track="{{ $track['url'] }}" data-colours="{{ json_encode((object) $track['colours']) }}" data-drawings="{{ json_encode($track['drawings'] ?? []) }}" data-icons="{{ json_encode($track['icons'] ?? null) }}" data-owners="{{ json_encode((object) ($track['owners'] ?? [])) }}" data-unit-names="{{ json_encode((object) ($track['units'] ?? [])) }}" @isset($track['stats']) data-stats="{{ $track['stats'] }}" @endisset @endif>
    <{{ $tag }} id="replay-map" class="scroll-mt-4 text-sm font-medium">@if ($heading === null)Map &middot; @if ($href !== null)<a href="{{ $href }}" class="underline-offset-4 hover:underline active:underline">{{ $title }}</a>@else{{ $title }}@endif @else{{ $heading }}@endif</{{ $tag }}>
    <div class="flex flex-col gap-3 rounded-lg border border-neutral-800 bg-card p-3">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
        <figure class="relative mx-auto w-full max-w-[36rem] overflow-hidden rounded-md bg-black" style="aspect-ratio: {{ $ratio }}">
            {{-- Everything under the units. units.ts zooms and pans it with the units, and keeps the marks their own size with `--map-zoom`. --}}
            <div data-map-layers class="absolute inset-0 origin-top-left">
            @if ($picture['from'] === 'placeholder')
                <x-assets.placeholder :of="$picture" :quiet="true" class="size-full !p-4" />
            @else
                <img src="{{ $picture['url'] }}" alt="Minimap of {{ $title }}" decoding="async" class="absolute inset-0 size-full object-fill">
            @endif
            @if ($layer !== null)
                {{-- One pixel a grid cell, stretched and smoothed by the browser as Coilbox's canvas is. --}}
                <img data-heat-view src="{{ $layer['url'] }}" alt="" class="absolute inset-0 size-full object-fill [filter:drop-shadow(0_0_1px_rgb(0_0_0/.8))_drop-shadow(0_0_3px_rgb(0_0_0/.5))]">
            @endif
            {{-- Start boxes and starts show under the units too, as Coilbox draws them. --}}
            @if ($card['boxes'] !== [])
                <svg viewBox="0 0 100 100" preserveAspectRatio="none" class="absolute inset-0 size-full" aria-hidden="true">
                    @foreach ($card['boxes'] as $box)
                        @php($w = ($box['right'] - $box['left']) * 100)
                        @php($h = ($box['bottom'] - $box['top']) * 100)
                        <rect x="{{ $box['left'] * 100 }}" y="{{ $box['top'] * 100 }}" width="{{ $w }}" height="{{ $h }}" fill="{{ $box['colour'] }}33" stroke="rgba(0,0,0,.6)" stroke-width="4" vector-effect="non-scaling-stroke" class="[stroke-width:calc(4px/var(--map-zoom,1))]" />
                        <rect x="{{ $box['left'] * 100 }}" y="{{ $box['top'] * 100 }}" width="{{ $w }}" height="{{ $h }}" fill="none" stroke="{{ $box['colour'] }}" stroke-width="2" vector-effect="non-scaling-stroke" class="[stroke-width:calc(2px/var(--map-zoom,1))]" />
                    @endforeach
                </svg>
                @foreach ($card['boxes'] as $box)
                    <span class="absolute origin-top-left rounded-br px-1 [scale:calc(1/var(--map-zoom,1))] text-[10px] font-bold leading-4 text-neutral-950" style="left: {{ $box['left'] * 100 }}%; top: {{ $box['top'] * 100 }}%; background: {{ $box['colour'] }}" aria-hidden="true">{{ $box['label'] }}</span>
                @endforeach
            @endif
            @foreach ($card['starts'] as $start)
                @if (isset($start['number']))
                    <span class="absolute flex h-4 min-w-4 -translate-x-1/2 [scale:calc(1/var(--map-zoom,1))] -translate-y-1/2 items-center justify-center rounded-full px-1 text-[10px] font-bold leading-none text-neutral-950 shadow-[0_0_0_1.5px_rgba(9,13,22,.9)]" style="left: {{ $start['left'] }}%; top: {{ $start['top'] }}%; background: {{ $start['colour'] }}" title="{{ $start['name'] }}" aria-hidden="true">{{ $start['number'] }}</span>
                @else
                    <span class="absolute size-3 -translate-x-1/2 [scale:calc(1/var(--map-zoom,1))] -translate-y-1/2 rounded-full border-2 border-white shadow-[0_0_0_1.5px_rgba(9,13,22,.9)]" style="left: {{ $start['left'] }}%; top: {{ $start['top'] }}%; background: {{ $start['colour'] }}" title="{{ $start['name'] }}"></span>
                @endif
            @endforeach
            @if ($track !== null)
                {{-- The battles going on at the clock's time (#914). battles.ts draws them. --}}
                <svg data-battle-outlines viewBox="0 0 100 100" preserveAspectRatio="none" class="absolute inset-0 size-full" aria-hidden="true"></svg>
            @endif
            </div>
            @if ($track !== null)
                <canvas data-units-canvas hidden class="absolute inset-0 size-full" role="img" aria-label="Units of the match over the minimap of {{ $title }}"></canvas>
                <div data-units-failed hidden class="absolute inset-0 flex items-center justify-center bg-neutral-950/75 p-6">
                    <p class="max-w-xs text-center text-sm text-neutral-200">The track could not be read from its mirror in this browser, so the units cannot play here. <a href="{{ $track['url'] }}" rel="nofollow" download class="font-medium text-white underline underline-offset-4">Download the track</a> to watch it in Coilbox.</p>
                </div>
            @endif
            <figcaption class="sr-only">
                Minimap of {{ $title }}@if ($shown !== []), showing {{ strtolower(implode(', ', $shown)) }}@endif.
                @foreach ($card['starts'] as $start) {{ $start['caption'] ?? $start['name'].' started at '.round($start['left']).'% across and '.round($start['top']).'% down.' }} @endforeach
            </figcaption>
        </figure>

        <div class="flex flex-col gap-3 text-sm sm:w-48 sm:shrink-0">
            @if ($track !== null)
                <div data-units-modes hidden role="group" aria-label="Map mode" class="grid grid-cols-2 gap-1 rounded-lg bg-neutral-900 p-1">
                    <button type="button" data-mode="heat" aria-pressed="true" class="rounded-md px-3 py-1.5 transition-colors aria-pressed:bg-neutral-700 aria-pressed:text-white text-neutral-400 hover:text-neutral-100">Heat</button>
                    <button type="button" data-mode="units" aria-pressed="false" class="rounded-md px-3 py-1.5 transition-colors aria-pressed:bg-neutral-700 aria-pressed:text-white text-neutral-400 hover:text-neutral-100">Units</button>
                </div>
                {{-- The unit clicked on the map (#913). units.ts fills it, and clears it when empty map is clicked. --}}
                <section data-unit-card hidden aria-live="polite" aria-labelledby="replay-unit-name" class="flex flex-col gap-2 rounded-md border border-neutral-700 bg-neutral-900 p-2 text-xs">
                    <div class="flex items-start gap-2">
                        <span class="size-12 shrink-0 overflow-hidden rounded bg-neutral-950"><img data-card-picture hidden alt="" width="48" height="48" decoding="async" class="size-12 object-cover"></span>
                        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <h3 id="replay-unit-name" data-card-name class="break-words text-sm font-medium text-neutral-100"></h3>
                            <p class="flex items-center gap-1.5 text-neutral-400"><span data-card-colour class="size-2.5 shrink-0 rounded-full" aria-hidden="true"></span><span data-card-owner class="min-w-0 break-words"></span></p>
                        </div>
                        <button type="button" data-card-close class="-m-1 flex size-8 shrink-0 items-center justify-center rounded-md text-base text-neutral-400 hover:text-neutral-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-400" aria-label="Close the unit's card">&times;</button>
                    </div>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                        <dt class="text-neutral-400">Health</dt><dd data-card-health class="tabular-nums text-neutral-200"></dd>
                        <dt class="text-neutral-400">Alive for</dt><dd data-card-age class="tabular-nums text-neutral-200"></dd>
                        <dt data-card-kills-row class="text-neutral-400">Kills</dt><dd data-card-kills-row data-card-kills class="tabular-nums text-neutral-200"></dd>
                    </dl>
                    <p data-card-death hidden class="text-red-300"></p>
                    <ul data-card-rings class="flex flex-col gap-1 text-neutral-400"></ul>
                </section>
            @endif
            <div data-heat-view class="flex flex-col gap-3">
            @if (count($card['layers']) > 1)
                <nav aria-label="Heat layer">
                    <ul class="flex flex-col gap-1.5">
                        @foreach ($card['layers'] as $key => $l)
                            <li><a href="{{ $layerHref($key) }}" @if ($key === $heat) aria-current="true" @endif class="block rounded-md px-3 py-1.5 transition-colors {{ $key === $heat ? 'bg-neutral-700 text-white' : 'bg-neutral-900 text-neutral-400 hover:text-neutral-100 active:text-neutral-100' }}">{{ $l['label'] }}</a></li>
                        @endforeach
                    </ul>
                </nav>
            @endif
            @if ($layer !== null)
                <div class="flex flex-col gap-1">
                    <p class="text-xs font-medium">{{ $layer['title'] }}</p>
                    <span class="h-2 rounded-full opacity-90" style="background: linear-gradient(to right, {{ $gradient }})" aria-hidden="true"></span>
                    <p class="text-xs text-neutral-400">{{ $layer['legend'] }}</p>
                </div>
            @elseif ($map === null)
                <p class="text-xs text-neutral-400">The hub's map catalogue does not have this map, so there is no heat and no start positions.</p>
            @else
                <p class="text-xs text-neutral-400">{{ $card['no_heat'] }}</p>
            @endif
            @if ($card['boxes'] !== [] || $card['starts'] !== [])
                {{-- A key to the marks on the map, each beside a small copy of its mark. The heat has its own above. --}}
                <ul class="flex flex-col gap-1.5 text-xs text-neutral-400">
                    @if ($card['boxes'] !== [])
                        <li class="flex items-center gap-2">
                            <span class="size-3.5 shrink-0 border-2 border-neutral-300 bg-neutral-300/20" aria-hidden="true"></span>
                            Start boxes, numbered by ally team
                        </li>
                    @endif
                    @if ($card['starts'] !== [])
                        <li class="flex items-center gap-2">
                            @if (isset($card['starts'][0]['number']))
                                <span class="flex h-4 min-w-4 shrink-0 items-center justify-center rounded-full bg-white px-1 text-[10px] font-bold leading-none text-neutral-950" aria-hidden="true">1</span>
                            @else
                                <span class="size-3 shrink-0 rounded-full border-2 border-white bg-neutral-500" aria-hidden="true"></span>
                            @endif
                            {{ $startsLabel }}
                        </li>
                    @endif
                </ul>
            @endif
            @if ($card['boxes'] === [] && $card['no_boxes'] !== null)
                <p class="text-xs text-neutral-400">{{ $card['no_boxes'] }}</p>
            @endif
            </div>
        </div>
    </div>
    @if ($track !== null)
        {{-- ReplayTimelineDock's controls for the units mode. --}}
        <div data-units-controls hidden class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <button type="button" data-play class="{{ $control }} w-20">Play</button>
            <label class="relative flex min-w-48 flex-1 items-center gap-2 text-xs text-neutral-400">
                <span class="sr-only">Match time</span>
                <input type="range" data-scrub min="0" max="0" step="1" value="0" class="h-9 w-full accent-amber-400">
                {{-- A bar for each battle (#914), in lanes where battles overlap. Inset by half the slider's handle, so a bar starts where the handle's middle is at its time. --}}
                <span data-battle-bars class="pointer-events-none absolute inset-x-2 bottom-0" aria-hidden="true"></span>
                {{-- A tick for each key moment (#915), at the top. They show who won, so they hide until the reader ticks "Show who won". --}}
                <span data-moment-marks class="pointer-events-none absolute inset-x-2 top-0 hidden h-2.5 [body:has(#replays-show-results:checked)_&]:block" aria-hidden="true"></span>
            </label>
            <output data-time class="text-xs tabular-nums text-neutral-300">0:00 / 0:00</output>
            <label class="flex items-center gap-1.5 text-xs text-neutral-400">
                Speed
                <select data-speed class="min-h-9 rounded-md border border-neutral-700 bg-neutral-950 px-2 text-sm text-neutral-100">
                    @foreach ([0.5, 1, 2, 4, 8, 16, 32] as $speed)
                        <option value="{{ $speed }}" @selected($speed === 1)>{{ $speed }}&times;</option>
                    @endforeach
                </select>
            </label>
            {{-- units.ts keeps these in the address as `marks=footprints` and `shots=off`. --}}
            <label class="flex min-h-9 items-center gap-1.5 text-xs text-neutral-400">
                <input type="checkbox" data-icons-switch @checked(request()->query('marks') !== 'footprints') class="size-4 accent-amber-400">
                Game icons
            </label>
            <label class="flex min-h-9 items-center gap-1.5 text-xs text-neutral-400">
                <input type="checkbox" data-effects @checked(request()->query('shots') !== 'off') class="size-4 accent-amber-400">
                Shots and explosions
            </label>
            {{-- Unit state (#912). units.ts keeps these as `bars=off`, `shields=off` and `cloak=on`. Cloak circles start off, as a cloaked army's circles cover the map. --}}
            <label class="flex min-h-9 items-center gap-1.5 text-xs text-neutral-400">
                <input type="checkbox" data-bars-switch @checked(request()->query('bars') !== 'off') class="size-4 accent-amber-400">
                Bars and marks
            </label>
            <label class="flex min-h-9 items-center gap-1.5 text-xs text-neutral-400">
                <input type="checkbox" data-shields-switch @checked(request()->query('shields') !== 'off') class="size-4 accent-amber-400">
                Shields
            </label>
            <label class="flex min-h-9 items-center gap-1.5 text-xs text-neutral-400">
                <input type="checkbox" data-cloak-switch @checked(request()->query('cloak') === 'on') class="size-4 accent-amber-400">
                Cloak circles
            </label>
            {{-- The match as one side saw it (#968). units.ts fills the sides and shows it for a track with sight, and keeps the choice as `as=1` for the first side. --}}
            <label data-view-as-label hidden class="flex min-h-9 items-center gap-1.5 text-xs text-neutral-400">
                View as
                <select data-view-as class="min-h-9 max-w-56 rounded-md border border-neutral-700 bg-neutral-950 px-2 text-sm text-neutral-100">
                    <option value="">Everyone</option>
                </select>
            </label>
            {{--
                A key to the marks on the units map. Colours match units.ts. An entry shows only while its mark can be drawn, following the switches without a page load (#952).
                The class shapes are drawn with game icons on, and footprints with them off. A track with no unit facts keeps footprints either way, and units.ts marks the section `data-footprints` for it.
            --}}
            <ul class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-neutral-400">
                {{-- The shapes for a unit with no icon, as icons.ts draws them. The aircraft (#950) faces right. --}}
                <li class="{{ $withShapes }}"><span class="size-2 bg-neutral-300" aria-hidden="true"></span>Building with no icon</li>
                <li class="{{ $withShapes }}"><span class="size-2 rotate-45 bg-neutral-300" aria-hidden="true"></span>Builder with no icon</li>
                <li class="{{ $withShapes }}"><span class="h-2 w-3 bg-neutral-300 [clip-path:polygon(0_0,100%_50%,0_100%)]" aria-hidden="true"></span>Aircraft with no icon</li>
                <li class="{{ $withShapes }}"><span class="size-2 rounded-full bg-neutral-300" aria-hidden="true"></span>Other unit with no icon</li>
                {{-- A footprint and its facing line, pointing right. --}}
                <li class="{{ $withFootprints }}"><span class="relative h-2 w-2.5 bg-neutral-300" aria-hidden="true"><span class="absolute left-full top-1/2 h-px w-1.5 -translate-y-1/2 bg-neutral-300"></span></span><span class="ml-1.5">Footprint, facing its way</span></li>
                <li class="flex items-center gap-1.5"><span class="size-2 bg-neutral-300 opacity-40" aria-hidden="true"></span>Being built</li>
                <li class="flex items-center gap-1.5"><span class="size-1.5 bg-[rgba(148,156,170,0.85)]" aria-hidden="true"></span>Wreck</li>
                <li class="{{ $withShots }}"><span class="h-0.5 w-2.5 -rotate-45 bg-[rgba(255,236,170,0.95)]" aria-hidden="true"></span>Shot in flight</li>
                <li class="{{ $withShots }}"><span class="size-2.5 rounded-full bg-[rgb(255,196,0)] opacity-90" aria-hidden="true"></span>Explosion or death</li>
                @if (($track['drawings'] ?? []) !== [])
                    <li data-drawing-key class="flex items-center gap-1.5"><span class="flex items-center" aria-hidden="true"><span class="h-0.5 w-2.5 bg-neutral-300"></span><span class="size-1.5 rounded-full bg-neutral-300"></span></span>Drawn by a player</li>
                @endif
                <li class="flex items-center gap-1.5"><span class="h-0.5 w-4 bg-[rgb(74,222,128)]" aria-hidden="true"></span>Health</li>
                <li class="flex items-center gap-1.5"><span class="h-0.5 w-4 bg-[rgb(96,165,250)]" aria-hidden="true"></span>Build progress</li>
                <li class="flex items-center gap-1.5"><span class="size-2.5 rounded-full border border-dashed border-neutral-200" aria-hidden="true"></span>Cloaked</li>
                <li class="flex items-center gap-1.5"><span class="size-2 rotate-45 bg-[rgb(196,181,253)]" aria-hidden="true"></span>Stunned</li>
                <li class="flex items-center gap-1.5"><span class="size-2.5 rounded-full border border-[rgb(96,165,250)]" aria-hidden="true"></span>Shield, red when drained</li>
                {{-- Shown while the map is viewed as one side, which units.ts marks `data-viewing-side`. --}}
                <li class="hidden items-center gap-1.5 [[data-viewing-side]_&]:flex"><span class="size-1.5 rounded-full bg-neutral-300 shadow-[0_0_0_1px_rgba(9,13,22,.9)]" aria-hidden="true"></span>On radar only</li>
                <li data-battle-key hidden class="flex items-center gap-1.5"><span class="size-2.5 border border-dashed border-pink-400" aria-hidden="true"></span>Battle, its area and time</li>
                <li data-moment-key hidden class="hidden items-center gap-1.5 [body:has(#replays-show-results:checked)_&]:flex"><span class="h-2.5 w-0.5 bg-sky-300" aria-hidden="true"></span>Key moment</li>
            </ul>
        </div>
        <p data-units-status hidden role="status" class="text-sm text-neutral-400"></p>
    @endif
    </div>
</section>
