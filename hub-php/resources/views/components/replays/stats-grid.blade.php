{{--
    Each team's value, units and losses at a chosen time (#905), from the
    replay's match stats file through MatchFigures. The server draws it for
    the address's `minutes`, or the end of the match. stats-grid.ts redraws it
    as the unit map's clock moves. From the reveal frame on, the figures show
    which side ran out of units, so the grid hides behind "Show who won".
--}}
@props(['figures', 'teams', 'minutes', 'gameId', 'base'])
@use('App\Domain\Replays\MatchFigures')
@use('App\Domain\Replays\ReplayPage')
@php
    $frame = $figures->frameOf($minutes);
    $sideOf = array_column(array_filter($teams, fn ($t) => $t['side'] !== null), 'side', 'team');
    $reveal = $figures->revealFrame($sideOf);
    $values = $figures->at($frame, array_column($teams, 'team'));
    $shades = [];
    foreach (array_keys(MatchFigures::COLUMNS) as $column) {
        $shades[$column] = MatchFigures::shades(array_map(fn ($v) => $v[$column], $values), in_array($column, MatchFigures::LOW_IS_GOOD, true));
    }
    $sides = [];
    foreach ($teams as $team) {
        $sides[$team['side'] ?? -1][] = $team;
    }
    ksort($sides);
    $clock = ReplayPage::duration(intdiv($frame - $figures->firstFrame(), $figures->framesPerSecond()));
    $shown = $minutes === null ? null : rtrim(rtrim(number_format($minutes, 2, '.', ''), '0'), '.');
    $field = 'w-32 rounded-md border border-neutral-500 bg-card px-2 py-1.5 text-sm text-neutral-100 placeholder:text-neutral-400';
@endphp
<section data-stats-grid data-url="{{ $figures->url($gameId) }}" data-reveal-frame="{{ $reveal }}" data-ending="{{ $frame >= $reveal ? 'true' : 'false' }}" class="group flex flex-col gap-2">
    <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
        <h2 class="text-sm font-medium">Teams at <span data-stats-time class="tabular-nums">{{ $clock }}</span></h2>
        <form method="get" action="{{ $base }}" class="flex flex-wrap items-end gap-2">
            <label class="flex flex-col gap-1 text-xs text-neutral-400">
                At minute
                <input type="text" inputmode="decimal" name="minutes" value="{{ $shown }}" placeholder="End of match" class="{{ $field }}">
            </label>
            <button type="submit" class="{{ App\Support\Ui::button('ghost', 'md') }} min-h-9">Apply</button>
        </form>
    </div>
    <p class="hidden text-sm text-neutral-400 group-data-[ending=true]:block [body:has(#replays-show-results:checked)_&]:hidden">At this time the figures show who won, so they are hidden with the result. <label for="replays-show-results" class="cursor-pointer text-neutral-300 underline underline-offset-4 hover:text-white">Show who won</label>, or choose an earlier minute.</p>
    <div class="flex flex-col gap-2 group-data-[ending=true]:hidden [body:has(#replays-show-results:checked)_&]:flex">
        <div class="overflow-x-auto rounded-lg border border-neutral-800 bg-card">
            <table class="w-full text-xs">
                <thead class="text-neutral-400">
                    <tr class="border-b border-neutral-800">
                        <th scope="col" class="px-3 py-2 text-left font-medium">Player</th>
                        @foreach (MatchFigures::COLUMNS as $label)
                            <th scope="col" class="px-2 py-2 text-right font-medium">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                @foreach ($sides as $side => $members)
                    <tbody class="border-b border-neutral-800 last:border-b-0">
                        <tr><th scope="colgroup" colspan="{{ count(MatchFigures::COLUMNS) + 1 }}" class="px-3 pb-1 pt-2 text-left font-medium text-neutral-400">{{ $side === -1 ? 'Unassigned' : 'Team '.($side + 1) }}</th></tr>
                        @foreach ($members as $i => $team)
                            <tr data-team="{{ $team['team'] }}">
                                <th scope="row" class="px-3 py-1.5 text-left font-normal"><span class="flex items-center gap-1.5"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $team['colour'] ?? '#94a3b8' }}"></span><span class="min-w-32 break-words">{{ $team['name'] }}</span></span></th>
                                @foreach (array_keys(MatchFigures::COLUMNS) as $column)
                                    @php
                                        $v = $values[$team['team']][$column];
                                        $colour = MatchFigures::shadeColour($shades[$column][$team['team']]);
                                    @endphp
                                    <td data-column="{{ $column }}" class="px-2 py-1.5 text-right tabular-nums"@if ($colour !== null) style="background-color: {{ $colour }}"@endif>{{ $v === null ? '-' : ReplayPage::total($v) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table>
        </div>
        <p class="text-xs text-neutral-400">Values are in metal, for units that were finished and alive. Army is units built to fight, both moving and fixed. Other is factories, builders, scouting, transports and anything unclassified. A greener cell is better against the other teams, and for losses fewer is better.@if ($values !== [] && reset($values)['lost'] === null) This replay's stats file is too old to hold losses and kills.@endif</p>
    </div>
</section>
