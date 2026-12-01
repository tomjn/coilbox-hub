{{--
    What the shared replays say about this game (#670): matches, maps, factions,
    units, openings and the game's own awards. `totals` is GameTotals::page.
    Figures follow the rule in App\Domain\Replays\Figures. A unit the catalogue
    knows links to its page, with its buildpic from `pictures` when the hub
    holds one, which also tells apart units that share a name.
--}}
@props(['totals', 'base', 'game' => null, 'pictures' => []])
@use('App\Domain\Games\UnitRelease')
@use('App\Domain\Replays\Figures')
@use('App\Domain\Replays\GameTotals')
@use('App\Domain\Replays\MapTotals')
@use('App\Domain\Replays\ReplayPage')
@use('App\Support\Ui')
@php
    $maps = $totals['maps'];
    // Each choice of version or of map dates keeps the other.
    $href = function (?string $version, bool $month, string $anchor) use ($base) {
        $query = http_build_query(array_filter(['version' => $version, 'maps' => $month ? 'month' : null], fn ($v) => $v !== null), '', '&', PHP_QUERY_RFC3986);

        return $base.($query === '' ? '' : '?'.$query).$anchor;
    };
    $term = 'text-sm uppercase tracking-wide text-neutral-400';
    $value = 'text-sm text-neutral-100';
    $note = 'text-sm text-pretty text-neutral-400';
    $th = 'py-2 pr-4 text-left font-normal';
    $num = 'py-2 pl-4 text-right whitespace-nowrap tabular-nums';
    $name = 'py-2 pr-4 text-left font-normal break-words text-neutral-100';
    $row = 'border-b border-neutral-900';
    $head = 'border-b border-neutral-800';
    $sequence = fn (array $entries) => implode(', then ', array_map(fn ($e) => $e['name'].($e['count'] > 1 ? " \u{00D7}".$e['count'] : ''), $entries));
    $unitTables = [
        ['title' => 'Units ordered most', 'amount' => 'Orders', 'rows' => $totals['orders'], 'games' => $totals['orders_from'], 'listed' => null, 'note' => 'An order is not always a finished unit.'],
        ['title' => 'Units finished most', 'amount' => 'Finished', 'rows' => $totals['finished'], 'games' => $totals['analysed'], 'listed' => $totals['matches'], 'note' => $totals['unnamed_finished'] > 0 ? number_format($totals['unnamed_finished']).' finished units have no name in their replay and are left out.' : ''],
        ['title' => 'Units that destroyed the most value', 'amount' => 'Metal destroyed', 'rows' => $totals['killers'], 'games' => $totals['analysed'], 'listed' => $totals['matches'], 'note' => 'The metal cost of finished enemy units each unit destroyed.'.($totals['unnamed_kills'] > 0 ? ' '.ReplayPage::total($totals['unnamed_kills']).' metal was destroyed by units with no name in their replay and is left out.' : '')],
    ];
@endphp
<section id="replay-figures" class="flex flex-col gap-8" aria-labelledby="replay-figures-title">
    <div class="flex flex-col gap-3">
        <h2 id="replay-figures-title" class="{{ $term }}">From shared replays</h2>
        @if (count($totals['versions']) > 1)
            <nav aria-label="Game version">
                <ul class="flex flex-wrap gap-2">
                    <li><a href="{{ $href(null, $maps['month'], '#replay-figures') }}" @if ($totals['version'] === null) aria-current="true" @endif class="{{ Ui::button($totals['version'] === null ? 'primary' : 'ghost', 'md') }}">All versions ({{ number_format($totals['all']) }})</a></li>
                    @foreach ($totals['versions'] as $version => $count)
                        <li><a href="{{ $href((string) $version, $maps['month'], '#replay-figures') }}" @if ($totals['version'] === (string) $version) aria-current="true" @endif class="{{ Ui::button($totals['version'] === (string) $version ? 'primary' : 'ghost', 'md') }}">{{ $version }} ({{ number_format($count) }})</a></li>
                    @endforeach
                </ul>
            </nav>
        @elseif ($totals['versions'] !== [])
            <p class="{{ $note }}">Version {{ array_key_first($totals['versions']) }}</p>
        @endif
        <x-replays.worked-out :at="$totals['worked_out_at']" />
        <x-replays.figures :games="$totals['matches']">
            <dl class="grid grid-cols-2 gap-6 sm:grid-cols-4">
                <div class="flex flex-col gap-1"><dt class="{{ $term }}">Matches</dt><dd class="{{ $value }}">{{ number_format($totals['matches']) }}</dd></div>
                <div class="flex flex-col gap-1"><dt class="{{ $term }}">Median length</dt><dd class="{{ $value }}">{{ ReplayPage::duration($totals['median']) }}</dd></div>
                <div class="flex flex-col gap-1"><dt class="{{ $term }}">Shortest</dt><dd class="{{ $value }}">{{ ReplayPage::duration($totals['shortest']) }}</dd></div>
                <div class="flex flex-col gap-1"><dt class="{{ $term }}">Longest</dt><dd class="{{ $value }}">{{ ReplayPage::duration($totals['longest']) }}</dd></div>
            </dl>
            <x-slot:note>Factions, units and openings count human players only.</x-slot:note>
        </x-replays.figures>
    </div>

    <div id="replay-maps" class="flex flex-col gap-3">
        <h3 id="replay-maps-title" class="text-sm font-medium">Maps played</h3>
        <nav aria-label="Dates of the maps played">
            <ul class="flex flex-wrap gap-2">
                @foreach (['All time' => false, 'Last '.GameTotals::MAPS_DAYS.' days' => true] as $label => $month)
                    <li><a href="{{ $href($totals['version'], $month, '#replay-maps') }}" @if ($maps['month'] === $month) aria-current="true" @endif class="{{ Ui::button($maps['month'] === $month ? 'primary' : 'ghost', 'md') }}">{{ $label }}</a></li>
                @endforeach
            </ul>
        </nav>
        <x-replays.figures :games="$maps['replays']">
            <table class="w-full text-sm" aria-labelledby="replay-maps-title">
                <thead class="text-neutral-400"><tr class="{{ $head }}"><th scope="col" class="{{ $th }}">Map</th><th scope="col" class="{{ $th }}">Most common team size</th><th scope="col" class="{{ $num }} font-normal">Matches</th></tr></thead>
                <tbody>
                    @foreach ($maps['rows'] as $map)
                        @php $sized = array_sum(array_column($map['sizes'], 'replays')); @endphp
                        <tr class="{{ $row }}">
                            <th scope="row" class="{{ $name }}">
                                @if ($map['page'] !== null)
                                    <a href="/map/{{ rawurlencode($map['page']['slug']) }}" class="inline-block py-0.5 underline underline-offset-4 decoration-neutral-500 hover:decoration-current">{{ $map['page']['title'] }}</a>
                                @else
                                    {{ $map['map'] }}
                                @endif
                            </th>
                            <td class="py-2 pr-4 text-neutral-100">{{ $sized === 0 ? Figures::NONE : (MapTotals::mostPlayed($map['sizes']) ?? 'No size ahead, from '.Figures::replays($sized)) }}</td>
                            <td class="{{ $num }} text-neutral-100">{{ number_format($map['matches']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <x-slot:note>@if ($maps['count'] > count($maps['rows']))The {{ count($maps['rows']) }} most played of {{ number_format($maps['count']) }} maps.@endif</x-slot:note>
        </x-replays.figures>
    </div>

    <div class="grid gap-8 md:grid-cols-2">
        <x-replays.team-sizes :sizes="$totals['sizes']" />
        <x-replays.faction-rates :rows="$totals['factions']" :games="$totals['factions_from']" :unknown="$totals['unknown']" />
    </div>

    <x-replays.figures title="One against one" :games="$totals['pairs_from']">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-neutral-400"><tr class="{{ $head }}"><th scope="col" class="{{ $th }}">Factions</th><th scope="col" class="{{ $th }}">Wins</th><th scope="col" class="{{ $num }} font-normal">Replays</th></tr></thead>
                    <tbody>
                        @foreach ($totals['pairs'] as $pair)
                            @php $won = $pair['first_won'] + $pair['second_won']; @endphp
                            <tr class="{{ $row }}">
                                <th scope="row" class="{{ $name }}">{{ $pair['first'] }} against {{ $pair['second'] }}</th>
                                <td class="py-2 pr-4 text-neutral-100">
                                    @if ($pair['mirror'])
                                        <span class="text-neutral-400">Same faction on both sides</span>
                                    @elseif ($won > 0)
                                        <div>{{ $pair['first'] }} {{ Figures::rate($pair['first_won'], $won) }}</div>
                                        <div>{{ $pair['second'] }} {{ Figures::rate($pair['second_won'], $won) }}</div>
                                    @else
                                        <div>{{ Figures::NONE }}</div>
                                    @endif
                                    @if ($pair['undecided'] > 0)
                                        <div class="text-neutral-400">{{ number_format($pair['undecided']) }} with no result</div>
                                    @endif
                                </td>
                                <td class="{{ $num }} text-neutral-400">{{ number_format($pair['matches']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        <x-slot:note>Only matches of one player against one player count.</x-slot:note>
    </x-replays.figures>

    <div class="grid gap-8 md:grid-cols-2">
        @foreach ($unitTables as $table)
                <x-replays.figures :title="$table['title']" :games="$table['rows'] === [] ? 0 : $table['games']" :listed="$table['listed']">
                    <table class="w-full text-sm">
                        <thead class="text-neutral-400"><tr class="{{ $head }}"><th scope="col" class="{{ $th }}">Unit</th><th scope="col" class="{{ $num }} font-normal">{{ $table['amount'] }}</th><th scope="col" class="{{ $num }} font-normal">Replays</th></tr></thead>
                        <tbody>
                            @foreach ($table['rows'] as $unit)
                                <tr class="{{ $row }}">
                                    <th scope="row" class="{{ $name }}">
                                        @if ($game !== null && ($unit['unit'] ?? null) !== null)
                                            <a href="/games/{{ $game }}/units/{{ UnitRelease::unitSegment($unit['unit']) }}" class="inline-flex items-center gap-2 py-0.5 underline-offset-4 hover:underline active:underline">
                                                @isset($pictures[$unit['unit']])
                                                    <img src="{{ $pictures[$unit['unit']]['url'] }}" alt="" width="{{ $pictures[$unit['unit']]['width'] }}" height="{{ $pictures[$unit['unit']]['height'] }}" loading="lazy" decoding="async" class="size-7 shrink-0 rounded bg-black object-cover"/>
                                                @else
                                                    @if ($pictures !== [])<span aria-hidden="true" class="size-7 shrink-0 rounded bg-neutral-900"></span>@endif
                                                @endisset
                                                <span>{{ $unit['name'] }}</span>
                                            </a>
                                        @elseif ($pictures !== [])
                                            <span class="inline-flex items-center gap-2 py-0.5"><span aria-hidden="true" class="size-7 shrink-0 rounded bg-neutral-900"></span><span>{{ $unit['name'] }}</span></span>
                                        @else
                                            {{ $unit['name'] }}
                                        @endif
                                    </th>
                                    <td class="{{ $num }} text-neutral-100">{{ ReplayPage::total($unit['amount']) }}</td>
                                    <td class="{{ $num }} text-neutral-400">{{ number_format($unit['replays']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <x-slot:note>{{ $table['note'] }}</x-slot:note>
                </x-replays.figures>
        @endforeach

        <x-replays.figures title="Common openings" :games="$totals['openings_from']">
                <ol class="flex flex-col">
                    @foreach ($totals['openings'] as $opening)
                        <li class="flex flex-col gap-1 border-b border-neutral-900 py-2 text-sm">
                            <span class="break-words text-neutral-100">{{ $sequence($opening['entries']) }}</span>
                            <span class="text-neutral-400">{{ number_format($opening['times']) }} of {{ number_format($totals['openings_of']) }} {{ $totals['openings_of'] === 1 ? 'opening' : 'openings' }}, in {{ Figures::replays($opening['replays']) }}</span>
                        </li>
                    @endforeach
                </ol>
            <x-slot:note>An opening is the first {{ GameTotals::OPENING_ENTRIES }} entries of a team&rsquo;s build orders, with repeat orders for one unit folded into one entry.</x-slot:note>
        </x-replays.figures>
    </div>

    @if ($totals['awards'] !== [] || $totals['records_awards'])
        <x-replays.figures title="Awards by faction" :games="$totals['awards_from']">
            <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($totals['awards'] as $award)
                    <li class="flex flex-col gap-2 rounded-md border border-neutral-800 bg-card p-4 text-sm">
                        <h4 class="font-medium text-neutral-100">{{ $award['title'] }}</h4>
                        <ul class="flex flex-col gap-1">
                            @foreach ($award['winners'] as $winner)
                                <li class="flex justify-between gap-4"><span class="min-w-0 break-words text-neutral-100">{{ $winner['faction'] ?? 'No known faction' }}</span><span class="shrink-0 tabular-nums text-neutral-400">{{ number_format($winner['times']) }} of {{ number_format($award['replays']) }}</span></li>
                            @endforeach
                        </ul>
                        <p class="text-neutral-400">{{ Figures::from($award['replays']) }}</p>
                    </li>
                @endforeach
            </ul>
            <x-slot:note>Only awards the game recorded count. An award an AI won is not counted.</x-slot:note>
        </x-replays.figures>
    @endif
</section>
