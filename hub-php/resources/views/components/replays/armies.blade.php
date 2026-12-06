{{--
    What each player owned at a chosen time (#906), from the replay's match
    stats file through Armies. One block for each player, grouped by side,
    with a bar splitting the player's value and a tile for each unit type the
    player has or had. The server draws every tile the player has at any time
    in the match and hides the ones not yet had, so armies.ts only shows,
    hides and counts as the unit map's clock moves, and no picture loads
    again. From the reveal frame on, the tab hides behind "Show who won", as
    the stats grid does.
--}}
@props(['figures', 'armies', 'teams', 'minutes', 'gameId', 'base', 'buildpics' => [], 'unitNames' => []])
@use('App\Domain\Replays\Armies')
@use('App\Domain\Replays\ReplayPage')
@php
    $frame = $figures->frameOf($minutes);
    $sideOf = array_column(array_filter($teams, fn ($t) => $t['side'] !== null), 'side', 'team');
    $reveal = $figures->revealFrame($sideOf);
    $ids = array_column($teams, 'team');
    $tiles = $armies->tiles($frame, $ids);
    $bars = $armies->bars($figures, $frame, $ids);
    $order = $armies->order();
    $types = $armies->types();
    $sides = [];
    foreach ($teams as $team) {
        $sides[$team['side'] ?? -1][] = $team;
    }
    ksort($sides);
    $clock = ReplayPage::duration(intdiv($frame - $figures->firstFrame(), $figures->framesPerSecond()));
    $shown = $minutes === null ? null : rtrim(rtrim(number_format($minutes, 2, '.', ''), '0'), '.');
    $field = 'w-32 rounded-md border border-neutral-500 bg-card px-2 py-1.5 text-sm text-neutral-100 placeholder:text-neutral-400';
    $segmentColours = ['army' => '#f87171', 'economy' => '#34d399', 'other' => '#60a5fa', 'production' => '#fbbf24'];
@endphp
<section data-armies data-url="{{ $figures->url($gameId) }}" data-reveal-frame="{{ $reveal }}" data-ending="{{ $frame >= $reveal ? 'true' : 'false' }}" class="group flex flex-col gap-3">
    <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
        <h2 class="text-sm font-medium">Armies at <span data-armies-time class="tabular-nums">{{ $clock }}</span></h2>
        <form method="get" action="{{ $base }}" class="flex flex-wrap items-end gap-2">
            <input type="hidden" name="tab" value="armies">
            <label class="flex flex-col gap-1 text-xs text-neutral-400">
                At minute
                <input type="text" inputmode="decimal" name="minutes" value="{{ $shown }}" placeholder="End of match" class="{{ $field }}">
            </label>
            <button type="submit" class="{{ App\Support\Ui::button('ghost', 'md') }} min-h-9">Apply</button>
        </form>
    </div>
    <p class="hidden text-sm text-neutral-400 group-data-[ending=true]:block [body:has(#replays-show-results:checked)_&]:hidden">At this time the armies show who won, so they are hidden with the result. <label for="replays-show-results" class="cursor-pointer text-neutral-300 underline underline-offset-4 hover:text-white">Show who won</label>, or choose an earlier minute.</p>
    <div class="flex flex-col gap-4 group-data-[ending=true]:hidden [body:has(#replays-show-results:checked)_&]:flex">
        @foreach ($sides as $side => $members)
            <section class="flex flex-col gap-2">
                <h3 class="text-xs font-medium text-neutral-400">{{ $side === -1 ? 'Unassigned' : 'Team '.($side + 1) }}</h3>
                @foreach ($members as $team)
                    @php
                        $bar = $bars[$team['team']];
                        $total = array_sum($bar);
                        $shares = App\Domain\Replays\SideBars::shares($bar);
                    @endphp
                    <article data-team="{{ $team['team'] }}" class="flex flex-col gap-2 rounded-lg border border-neutral-800 bg-card p-3">
                        <h4 class="flex flex-wrap items-center justify-between gap-x-3 text-sm">
                            <span class="flex min-w-0 items-center gap-1.5"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $team['colour'] ?? '#94a3b8' }}"></span><span class="break-words">{{ $team['name'] }}</span></span>
                            <span class="text-xs text-neutral-400">Value <span data-total class="font-medium tabular-nums text-neutral-100">{{ ReplayPage::total($total) }}</span></span>
                        </h4>
                        <div aria-hidden="true" class="flex h-2 gap-px overflow-hidden rounded-full bg-neutral-800">
                            @foreach (Armies::SEGMENTS as $segment => $label)
                                <span data-share="{{ $segment }}" class="h-full" style="width: {{ $shares[$segment] }}%; background: {{ $segmentColours[$segment] }}"></span>
                            @endforeach
                        </div>
                        <dl class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-neutral-400">
                            @foreach (Armies::SEGMENTS as $segment => $label)
                                <div class="flex items-center gap-1.5"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $segmentColours[$segment] }}"></span><dt>{{ $label }}</dt><dd data-amount="{{ $segment }}" class="tabular-nums text-neutral-100">{{ ReplayPage::total($bar[$segment]) }}</dd></div>
                            @endforeach
                        </dl>
                        <ul class="flex flex-wrap gap-1.5" aria-label="Units of {{ $team['name'] }}">
                            @foreach ($order[$team['team']] ?? [] as $type)
                                @php
                                    $name = $types[$type]['name'];
                                    $label = $unitNames[$name] ?? $name;
                                    $tile = $tiles[$team['team']][$type] ?? null;
                                @endphp
                                <li data-type="{{ $type }}" @if ($tile === null) hidden @endif title="{{ $label }}" class="flex w-[4.5rem] flex-col items-center gap-0.5 rounded-md border border-neutral-800 bg-neutral-900/60 p-1 text-center">
                                    <span class="size-12 overflow-hidden rounded-sm bg-neutral-900">
                                        @isset($buildpics[$name])
                                            <img src="{{ $buildpics[$name] }}" alt="" width="48" height="48" loading="lazy" decoding="async" class="size-12 object-cover">
                                        @endisset
                                    </span>
                                    <span class="line-clamp-2 w-full break-words text-[11px] leading-tight text-neutral-300">{{ $label }}</span>
                                    <span class="text-sm font-semibold tabular-nums"><span data-count="alive">{{ $tile['alive'] ?? 0 }}</span><span class="sr-only"> alive</span></span>
                                    <span class="flex gap-1.5 text-[11px] leading-tight tabular-nums">
                                        <span data-show="building" class="text-amber-400" @if (($tile['building'] ?? 0) === 0) hidden @endif>+<span data-count="building">{{ $tile['building'] ?? 0 }}</span><span class="sr-only"> being built</span></span>
                                        <span data-show="lost" class="text-red-400" @if (($tile['lost'] ?? 0) === 0) hidden @endif>&minus;<span data-count="lost">{{ $tile['lost'] ?? 0 }}</span><span class="sr-only"> lost</span></span>
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </article>
                @endforeach
            </section>
        @endforeach
        <p class="text-xs text-neutral-400">Values are in metal. Army, economy and other are units that were finished and alive, split as in the Summary tab's table, and in production is what had been built so far of units still being built. On each tile the large number is how many were alive, amber with a plus is how many were being built, and red with a minus is how many had been lost. A unit given to another player moves to their block and is not counted as lost. Buildings come first: what the player started with, factories, economy and defence. The rest follow by metal cost, cheapest first, and can include buildings the stats file cannot tell from units that move.</p>
    </div>
</section>
