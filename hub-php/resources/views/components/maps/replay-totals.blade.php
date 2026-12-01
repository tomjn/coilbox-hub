{{--
    What the shared replays say about this map version (#669): match lengths,
    team sizes, factions, the heat of orders, deaths and damage on the minimap, and how each start
    area did. `totals` is MapTotals::page. Figures follow the rule in
    App\Domain\Replays\Figures.
--}}
@props(['totals', 'title', 'heat', 'base'])
@use('App\Domain\Replays\Figures')
@use('App\Domain\Replays\MapTotals')
@use('App\Domain\Replays\ReplayPage')
@php
    $term = 'text-sm uppercase tracking-wide text-neutral-400';
    $value = 'text-sm text-neutral-100';
    // Layers the card cannot offer, so their absence is said rather than left out.
    $missing = array_values(array_diff_key(['orders' => 'orders', 'deaths' => 'deaths', 'damage' => 'damage dealt'], $totals['card']['layers']));
@endphp
<x-replays.worked-out :at="$totals['worked_out_at']" />

<x-replays.figures :games="$totals['matches']">
    <dl class="grid grid-cols-2 gap-6 sm:grid-cols-4">
        <div class="flex flex-col gap-1"><dt class="{{ $term }}">Matches</dt><dd class="{{ $value }}">{{ number_format($totals['matches']) }}</dd></div>
        <div class="flex flex-col gap-1"><dt class="{{ $term }}">Median length</dt><dd class="{{ $value }}">{{ ReplayPage::duration($totals['median']) }}</dd></div>
        <div class="flex flex-col gap-1"><dt class="{{ $term }}">Shortest</dt><dd class="{{ $value }}">{{ ReplayPage::duration($totals['shortest']) }}</dd></div>
        <div class="flex flex-col gap-1"><dt class="{{ $term }}">Longest</dt><dd class="{{ $value }}">{{ ReplayPage::duration($totals['longest']) }}</dd></div>
    </dl>
    <x-slot:note>Factions count human players only.</x-slot:note>
</x-replays.figures>

<div class="grid gap-8 md:grid-cols-2">
    <x-replays.team-sizes :sizes="$totals['sizes']" :headline="MapTotals::mostPlayed($totals['sizes'])" />
    @forelse ($totals['factions'] as $faction)
        <x-replays.faction-rates :title="count($totals['factions']) > 1 ? 'Win rate by faction in '.$faction['game'] : 'Win rate by faction'" :rows="$faction['rows']" :games="$faction['from']" :unknown="$faction['unknown']" />
    @empty
        <x-replays.figures title="Win rate by faction" :games="0" />
    @endforelse
</div>

<x-replays.map-card :card="$totals['card']" :title="$title" :heat="$heat" :base="$base" heading="Where it is played" tag="h3" anchor="#replay-map" />

@if ($missing !== [] && $totals['card']['layers'] !== [])
    <x-replays.figures :title="ucfirst(implode(' and ', $missing))" :games="0" />
@endif

<x-replays.figures title="Start areas" :games="$totals['areas'] === [] ? 0 : $totals['areas_from']">
    @php
        // The From column goes only when the line under the table says every area's count.
        $everyReplay = MapTotals::sharedAreaReplays($totals['areas']) === $totals['areas_from'];
        $areaCount = count($totals['areas']);
    @endphp
    <details class="group flex flex-col gap-2" @if (! MapTotals::areasFolded($totals)) open @endif>
        <summary class="cursor-pointer list-none py-1 text-sm text-neutral-400 [&::-webkit-details-marker]:hidden">
            {{ $areaCount === 1 ? '1 start area' : $areaCount.' start areas' }}. <span class="underline group-open:hidden">Show start areas</span><span class="hidden underline group-open:inline">Hide start areas</span>
        </summary>
        @if (MapTotals::areasFolded($totals))
            <p class="mt-2 text-sm text-neutral-400">Fewer replays than start areas, so each area&rsquo;s record rests on very few matches.</p>
        @endif
        <div class="mt-2 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="text-neutral-400">
                    <tr class="border-b border-neutral-800">
                        <th scope="col" class="py-2 pr-4 font-normal">Area</th>
                        <th scope="col" class="py-2 pr-4 font-normal">Result</th>
                        @if (! $everyReplay)
                            <th scope="col" class="py-2 text-right font-normal">From</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($totals['areas'] as $area)
                        <tr class="border-b border-neutral-900">
                            <th scope="row" class="py-2 pr-4 font-normal text-neutral-100">{{ $area['number'] }}@if ($area['declared']) <span class="text-neutral-400">(map position)</span>@endif</th>
                            <td class="py-2 pr-4 text-neutral-100">{{ ucfirst(MapTotals::record($area)) }}</td>
                            @if (! $everyReplay)
                                <td class="py-2 text-right whitespace-nowrap text-neutral-400">{{ Figures::replays($area['replays']) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="mt-2 text-sm text-neutral-400">A start near one of the map&rsquo;s own positions counts there. Other starts close to each other make one area. A team wins when its side does, and a match nobody won counts as no result.</p>
    </details>
</x-replays.figures>
