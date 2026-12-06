{{--
    Side against side at a chosen time (#910). Each row is one figure, with
    each side's amount and a bar shared out between the sides. Values come
    from the match stats file through MatchFigures and production from the
    statistics history, through SideBars. The server draws it for the
    address's `minutes`, and side-bars.ts redraws it as the unit map's clock
    moves. It hides with the stats grid from the same reveal frame.
--}}
@props(['figures', 'teams', 'history', 'minutes', 'gameId'])
@use('App\Domain\Replays\ReplayPage')
@use('App\Domain\Replays\SideBars')
@php
    $frame = $figures->frameOf($minutes);
    $sideOf = [];
    foreach ($teams as $team) {
        $sideOf[$team['team']] = $team['side'] ?? -1;
    }
    $reveal = $figures->revealFrame(array_filter($sideOf, fn ($side) => $side !== -1));
    $values = $figures->at($frame, array_keys($sideOf));
    $sides = [];
    // Each side is its first team's colour, as its start box on the map is.
    foreach ($teams as $team) {
        $side = $sideOf[$team['team']];
        $sides[$side] ??= ['name' => $side === -1 ? 'Unassigned' : 'Team '.($side + 1), 'colour' => $team['colour'] ?? '#94a3b8'];
    }
    ksort($sides);
    // Production is shown only when every team has a history to read it from.
    $series = [];
    foreach ($history['teams'] ?? [] as $team) {
        $series[$team['team']] = $team['series'];
    }
    $produced = $series !== [] && array_diff(array_keys($sideOf), array_keys($series)) === [];
    $rows = [];
    foreach (SideBars::ROWS as $row => $label) {
        if (isset(SideBars::PRODUCTION[$row])) {
            if (! $produced) {
                continue;
            }
            $byTeam = array_map(fn ($s) => SideBars::rate($s[SideBars::PRODUCTION[$row]], $frame, $figures->framesPerSecond()), $series);
        } else {
            $byTeam = array_map(fn ($v) => $v[$row], $values);
        }
        $amounts = SideBars::sum($byTeam, $sideOf);
        if (in_array(null, $amounts, true)) {
            continue;
        }
        ksort($amounts);
        $rows[$row] = ['label' => $label, 'amounts' => $amounts, 'shares' => SideBars::shares($amounts)];
    }
    // What the browser needs to work production out again as the clock moves.
    $browser = $produced ? array_map(fn ($s) => array_intersect_key($s, array_flip(SideBars::PRODUCTION)), $series) : null;
    $clock = ReplayPage::duration(intdiv($frame - $figures->firstFrame(), $figures->framesPerSecond()));
@endphp
<section data-side-bars data-url="{{ $figures->url($gameId) }}" data-reveal-frame="{{ $reveal }}" data-ending="{{ $frame >= $reveal ? 'true' : 'false' }}" data-sides="{{ json_encode($sideOf, JSON_FORCE_OBJECT) }}" @if ($browser !== null) data-history="{{ json_encode($browser) }}" @endif class="group flex flex-col gap-2">
    <h2 class="text-sm font-medium">Sides at <span data-side-bars-time class="tabular-nums">{{ $clock }}</span></h2>
    <p class="hidden text-sm text-neutral-400 group-data-[ending=true]:block [body:has(#replays-show-results:checked)_&]:hidden">At this time the bars show who won, so they are hidden with the result. <label for="replays-show-results" class="cursor-pointer text-neutral-300 underline underline-offset-4 hover:text-white">Show who won</label>, or choose an earlier minute.</p>
    <div class="flex flex-col gap-2 group-data-[ending=true]:hidden [body:has(#replays-show-results:checked)_&]:flex">
        <dl class="flex flex-col gap-3 rounded-lg border border-neutral-800 bg-card p-3 text-xs">
            @foreach ($rows as $row => $r)
                <div data-row="{{ $row }}" class="flex flex-col gap-1">
                    <dt class="text-neutral-400">{{ $r['label'] }}</dt>
                    <dd class="flex flex-wrap justify-between gap-x-4 gap-y-1">
                        @foreach ($sides as $side => $s)
                            <span class="flex items-center gap-1.5"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $s['colour'] }}"></span>{{ $s['name'] }} <span data-amount="{{ $side }}" class="font-medium tabular-nums text-neutral-100">{{ ReplayPage::total($r['amounts'][$side]) }}</span></span>
                        @endforeach
                    </dd>
                    <dd aria-hidden="true" class="flex h-2 gap-px overflow-hidden rounded-full bg-neutral-800">
                        @foreach ($sides as $side => $s)
                            <span data-share="{{ $side }}" class="h-full" style="width: {{ $r['shares'][$side] }}%; background: {{ $s['colour'] }}"></span>
                        @endforeach
                    </dd>
                </div>
            @endforeach
        </dl>
        <p class="text-xs text-neutral-400">Each bar shares the figure out between the sides. Values are in metal, as in the table above.@if ($produced) Production is the amount made over the minute before, from the replay's statistics history.@else This replay has no statistics history, so production is left out.@endif @if (! isset($rows['value_killed'])) This replay's stats file is too old to hold kills.@endif</p>
    </div>
</section>
