{{--
    How each unit type of one team did over the whole match (#911), from the
    replay's match stats file through UnitStats. The team, the sort and the
    chosen row are links, so the tab works without JavaScript. Whole match
    figures such as a lost commander give the result away, so the tab hides
    behind "Show who won".
    `part` draws the heading and team choice (`top`) or the table and what the
    chosen row killed (`table`), so the page can give the table more width
    than the map leaves beside it (#943).
--}}
@props(['units', 'team', 'sort', 'rows', 'row', 'matchups', 'base', 'game', 'catalogued' => [], 'buildpics' => [], 'unitNames' => [], 'part' => 'top'])
@use('App\Domain\Replays\ReplayPage')
@use('App\Domain\Replays\UnitStats')
@php
    $muted = 'text-neutral-400';
    $link = 'underline underline-offset-4 hover:text-white active:text-white';
    $href = fn (array $query) => $base.'?'.http_build_query(array_merge(['tab' => 'units', 'team' => $team, 'sort' => $sort], $query)).'#replay-units';
    $label = fn (string $name) => $unitNames[$name] ?? $name;
    $columns = array_filter(UnitStats::SORTS, fn ($_, $key) => $units->damageRecorded() || ! in_array($key, ['dealt', 'taken'], true), ARRAY_FILTER_USE_BOTH);
    $damage = $units->matchupDamage();
@endphp
@if ($part === 'top')
<section data-unit-stats class="flex flex-col gap-3">
    <h2 class="text-sm font-medium">Units</h2>
    @if (! $units->analysed() || $team === null)
        <p class="text-sm {{ $muted }}">This replay's stats file has no figures by unit type.</p>
    @else
        <p class="text-sm {{ $muted }} [body:has(#replays-show-results:checked)_&]:hidden">Whole match figures are hidden with the result. <label for="replays-show-results" class="cursor-pointer text-neutral-300 underline underline-offset-4 hover:text-white">Show who won</label></p>
        <nav aria-label="Team" class="hidden [body:has(#replays-show-results:checked)_&]:block">
            <ul class="flex flex-wrap gap-1.5 text-sm">
                @foreach ($units->teams() as $choice)
                    <li><a href="{{ $href(['team' => $choice['team']]) }}" @if ($choice['team'] === $team) aria-current="true" @endif class="flex min-h-9 items-center gap-1.5 rounded-md border px-3 py-1.5 transition-colors {{ $choice['team'] === $team ? 'border-neutral-500 bg-neutral-800 text-white' : 'border-neutral-800 text-neutral-300 hover:border-neutral-600 hover:text-white' }}"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $choice['colour'] ?? '#94a3b8' }}"></span>{{ $choice['name'] }}</a></li>
                @endforeach
            </ul>
        </nav>
    @endif
</section>
@elseif ($units->analysed() && $team !== null)
        <div id="replay-units" class="hidden scroll-mt-4 flex-col gap-3 [body:has(#replays-show-results:checked)_&]:flex">
            {{-- Relative, so the links' screen reader text scrolls with the table instead of widening the page. --}}
            <div class="relative overflow-x-auto rounded-lg border border-neutral-800 bg-card">
                <table class="w-full text-left text-sm">
                    <thead class="text-xs {{ $muted }}">
                        <tr>
                            @foreach ($columns as $key => $heading)
                                <th scope="col" @if ($key === $sort) aria-sort="{{ $key === 'name' ? 'ascending' : 'descending' }}" @endif class="px-1.5 py-2 font-normal {{ $key === 'name' ? 'pl-2' : 'text-right' }}">
                                    <a href="{{ $href(['sort' => $key, 'unit' => $row['name'] ?? null]) }}" class="{{ $key === $sort ? 'text-white underline underline-offset-4' : 'hover:text-white hover:underline underline-offset-4' }}">{{ $heading }}</a>
                                </th>
                            @endforeach
                            @if ($units->hasMatchups())
                                <th scope="col" class="px-1.5 py-2 font-normal"><span class="sr-only">What it killed and what killed it</span></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $entry)
                            @php $chosen = $row !== null && $row['type'] === $entry['type']; @endphp
                            <tr data-unit-row="{{ $entry['name'] }}" @if ($chosen) aria-current="true" @endif class="border-t border-neutral-800 {{ $chosen ? 'bg-neutral-800/70' : '' }}">
                                <th scope="row" class="py-1.5 pl-2 pr-1.5 font-normal">
                                    <span class="flex min-w-28 items-center gap-2">
                                        <span class="size-8 shrink-0 overflow-hidden rounded-sm bg-neutral-900">
                                            @isset($buildpics[$entry['name']])
                                                <img src="{{ $buildpics[$entry['name']] }}" alt="" width="32" height="32" loading="lazy" decoding="async" class="size-8 object-cover">
                                            @endisset
                                        </span>
                                        @isset($catalogued[$entry['name']])
                                            <a href="/games/{{ $game }}/units/{{ rawurlencode($entry['name']) }}" class="min-w-0 break-words {{ $link }}">{{ $label($entry['name']) }}</a>
                                        @else
                                            <span class="min-w-0 break-words">{{ $label($entry['name']) }}</span>
                                        @endisset
                                    </span>
                                </th>
                                <td class="px-1.5 py-1.5 text-right tabular-nums">{{ number_format($entry['built']) }}</td>
                                <td class="px-1.5 py-1.5 text-right tabular-nums">{{ number_format($entry['lost']) }}</td>
                                <td class="px-1.5 py-1.5 text-right tabular-nums">{{ number_format($entry['kills']) }}</td>
                                <td class="px-1.5 py-1.5 text-right tabular-nums">{{ ReplayPage::total($entry['killedMetal']) }}</td>
                                <td class="px-1.5 py-1.5 text-right tabular-nums">{{ ReplayPage::total($entry['lostMetal']) }}</td>
                                @if ($units->damageRecorded())
                                    <td class="px-1.5 py-1.5 text-right tabular-nums">{{ ReplayPage::total($entry['damageDealt']) }}</td>
                                    <td class="px-1.5 py-1.5 text-right tabular-nums">{{ ReplayPage::total($entry['damageTaken']) }}</td>
                                @endif
                                <td class="px-1.5 py-1.5 text-right tabular-nums">@if ($entry['return'] === null)<span class="{{ $muted }}" title="No metal spent">&ndash;</span>@else{{ number_format($entry['return'], 2) }}@endif</td>
                                @if ($units->hasMatchups())
                                    <td class="py-1.5 pl-1.5 pr-2 text-right">
                                        <a href="{{ $href($chosen ? [] : ['unit' => $entry['name']]) }}" class="whitespace-nowrap {{ $link }}">{{ $chosen ? 'Hide' : 'Kills' }}<span class="sr-only"> of {{ $label($entry['name']) }}</span></a>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="text-xs {{ $muted }}">Values are in metal.@if (! $units->damageRecorded()) Damage was not recorded in this match.@endif</p>
            @if ($row !== null && $matchups !== null)
                <section data-unit-matchups class="flex flex-col gap-3 rounded-lg border border-neutral-800 bg-card p-3">
                    <h3 class="text-sm font-medium">{{ $label($row['name']) }}</h3>
                    @foreach (['killed' => 'What it killed', 'killedBy' => 'What killed it'] as $side => $heading)
                        <div data-matchups="{{ $side }}" class="flex flex-col gap-1.5">
                            <h4 class="text-xs font-medium {{ $muted }}">{{ $heading }}</h4>
                            @if ($matchups[$side] === [])
                                <p class="text-sm {{ $muted }}">Nothing.</p>
                            @else
                                <table class="w-full text-left text-sm">
                                    <thead class="text-xs {{ $muted }}">
                                        <tr>
                                            <th scope="col" class="w-8 py-1 pr-2 font-normal"><span class="sr-only">Picture</span></th>
                                            <th scope="col" class="py-1 pr-3 font-normal">Unit</th>
                                            <th scope="col" class="py-1 pr-3 text-right font-normal">Kills</th>
                                            <th scope="col" class="py-1 pr-3 text-right font-normal">Value killed</th>
                                            @if ($damage)
                                                <th scope="col" class="py-1 text-right font-normal">Damage</th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($matchups[$side] as $other)
                                            <tr class="border-t border-neutral-800">
                                                <td class="py-1 pr-2">
                                                    <span class="block size-7 overflow-hidden rounded-sm bg-neutral-900">
                                                        @isset($buildpics[$other['name']])
                                                            <img src="{{ $buildpics[$other['name']] }}" alt="" width="28" height="28" loading="lazy" decoding="async" class="size-7 object-cover">
                                                        @endisset
                                                    </span>
                                                </td>
                                                <th scope="row" class="py-1 pr-3 font-normal">
                                                    @isset($catalogued[$other['name']])
                                                        <a href="/games/{{ $game }}/units/{{ rawurlencode($other['name']) }}" class="{{ $link }}">{{ $label($other['name']) }}</a>
                                                    @else
                                                        {{ $label($other['name']) }}
                                                    @endisset
                                                </th>
                                                <td class="py-1 pr-3 text-right tabular-nums">{{ number_format($other['kills']) }}</td>
                                                <td class="py-1 pr-3 text-right tabular-nums">{{ ReplayPage::total($other['killedMetal']) }}</td>
                                                @if ($damage)
                                                    <td class="py-1 text-right tabular-nums">{{ ReplayPage::total($other['damage']) }}</td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif
        </div>
@endif
