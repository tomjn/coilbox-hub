{{--
    ReplayBuildOrders and ReplayOpeningSplit: what each team ordered built,
    the opening up to a chosen minute and what it cost by kind of unit. The
    minute is a form field sent in the address, so it works without JavaScript.
    `buildpics` is each unit's buildpic address by unit name, where the game's
    catalogue has one. `ready` is each team's first finishes from an analysis
    (#804), null when the replay has none, cut at the same minute as the
    orders. `analysed` says whether the replay has an analysis at all.
    `list` picks what the time axis shows for every team when there are ready
    times, `ready` or `orders`, as a link so it works without JavaScript.
    `part` draws only the controls and cost table (`top`) or only the time
    axis (`axis`), so a page can give the axis more width than the controls.
--}}
@props(['builds', 'units', 'minutes', 'action', 'buildpics' => [], 'ready' => null, 'list' => 'ready', 'analysed' => false, 'part' => 'all'])
@use('App\Domain\Replays\ReplayPage')
@php
    // An analysis that finished nothing has no ready times to show or switch to.
    $noneFinished = $ready === [];
    $ready = $noneFinished ? null : $ready;
    // Every team gets a column, so the table has one for each team in the match, empty or not.
    $openings = array_map(fn ($b) => [
        'build' => $b,
        'opening' => ReplayPage::opening($b['orders'], $units, $minutes),
        'all' => ReplayPage::opening($b['orders'], $units, null),
        'ready' => array_map(
            fn ($e) => ['time' => ReplayPage::duration($e['seconds'])] + $e,
            array_values(array_filter($ready[$b['team']] ?? [], fn ($e) => $minutes === null || $e['seconds'] <= $minutes * 60)),
        ),
    ], $builds);
    $anything = array_filter($builds, fn ($b) => $b['orders'] !== [] || ($ready[$b['team']] ?? []) !== []) !== [];
    // The cost table is about orders, so a team that gave none is not in it.
    $ordered = array_values(array_filter($openings, fn ($o) => $o['build']['orders'] !== []));
    $buckets = ['economy' => 'Economy', 'defence' => 'Defence', 'offence' => 'Offence', 'other' => 'Other', 'unclassified' => 'Unclassified'];
    $shown = $minutes === null ? null : rtrim(rtrim(number_format($minutes, 2, '.', ''), '0'), '.');
    $field = 'w-32 rounded-md border border-neutral-500 bg-card px-2 py-1.5 text-sm text-neutral-100 placeholder:text-neutral-400';
    $chip = 'inline-flex min-h-8 items-center rounded-full border px-3 text-sm transition-colors';
    $chipOff = 'border-neutral-800 text-neutral-300 hover:border-neutral-600 hover:text-neutral-100 active:border-neutral-500 active:text-neutral-100';
    $chipOn = 'border-neutral-200 bg-neutral-200 font-medium text-neutral-900';
    $presets = ['Whole match' => null, 'First 5 min' => 5.0, 'First 10 min' => 10.0, 'First 15 min' => 15.0];
    // Without ready times the orders are the only list.
    $list = $ready === null ? 'orders' : $list;
    $href = fn (?string $m, string $l) => $action.'?tab=builds'.($m === null ? '' : '&minutes='.$m).($l === 'orders' && $ready !== null ? '&list=orders' : '');
    // The switch keeps the minutes as given, not as shown rounded, so the cut stays where it was.
    $given = $minutes === null ? null : (string) $minutes;
    $presetHref = fn (?float $m) => $href($m === null ? null : (string) (int) $m, $list);
    $lists = ['ready' => 'First finished', 'orders' => 'Orders given'];
    $columns = array_map(fn ($o) => [
        'team' => $o['build']['team'], 'name' => $o['build']['name'], 'colour' => $o['build']['colour'],
        'note' => $list === 'ready'
            ? ($o['ready'] === [] ? ($shown === null ? 'Nothing finished.' : 'Nothing finished yet.') : null)
            : ($o['opening']['entries'] === [] ? ($o['all']['entries'] === [] ? 'No orders.' : 'No orders yet.') : null),
    ], $openings);
    $caption = ($list === 'ready' ? 'First finished' : ($ready === null ? 'Opening' : 'Orders given')).($shown === null ? '' : ', first '.$shown.' min');
    $byTeam = fn (string $key) => array_column(array_map(fn ($o) => [$o['build']['team'], $key === 'ready' ? $o['ready'] : $o[$key]['entries']], $openings), 1, 0);
@endphp
@if ($part === 'axis')
    @if ($anything)<div {{ $attributes->class('flex flex-col gap-3') }}>@endif
@else
<section class="flex flex-col gap-3">
    <h2 class="text-sm font-medium">Build orders</h2>
    @if ($ready === null)
        <p class="text-sm text-neutral-400">{{ $noneFinished ? "The replay's analysis has no ready times." : ($analysed ? 'Ready times have not been worked out for this replay yet.' : 'Ready times need an analysis of this replay.') }} The times below are when orders were given, not when anything was finished.</p>
    @else
        <p class="text-sm text-neutral-400">First finished is when each kind of building or unit was first ready, from the replay's analysis. Orders given is when it was asked for. Starting units are not listed, and neither is a unit the replay's summary does not name.</p>
    @endif
    @if (! $anything)
        <p class="text-sm text-neutral-400">Nobody ordered anything built in this match.</p>
    @else
        <div class="flex flex-wrap items-end gap-x-4 gap-y-2">
            <div role="group" aria-labelledby="replay-opening-presets" class="flex flex-col gap-1">
                <span id="replay-opening-presets" class="text-xs text-neutral-400">Opening</span>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($presets as $label => $preset)
                        <a href="{{ $presetHref($preset) }}" @if ($minutes === $preset) aria-current="true" @endif class="{{ $chip }} {{ $minutes === $preset ? $chipOn : $chipOff }}">{{ $label }}</a>
                    @endforeach
                </div>
            </div>
            <form method="get" action="{{ $action }}" class="flex flex-wrap items-end gap-2">
                <input type="hidden" name="tab" value="builds">
                @if ($ready !== null && $list === 'orders')
                    <input type="hidden" name="list" value="orders">
                @endif
                <label class="flex flex-col gap-1 text-xs text-neutral-400">
                    Or up to minute
                    <input type="text" inputmode="decimal" name="minutes" value="{{ $shown }}" placeholder="Whole match" class="{{ $field }}">
                </label>
                <button type="submit" class="{{ App\Support\Ui::button('ghost', 'md') }} min-h-9">Apply</button>
            </form>
        </div>

        @if ($ordered !== [])
        <div class="flex flex-col gap-1">
            <h3 class="text-xs font-medium">{{ $shown === null ? 'Cost by kind of unit' : 'Cost by kind of unit, to minute '.$shown }}</h3>
            <div class="overflow-x-auto rounded-lg border border-neutral-800 bg-card">
                <table class="w-full text-xs">
                    <thead class="text-neutral-400">
                        <tr class="border-b border-neutral-800">
                            <th scope="col" class="px-3 py-2 text-left font-medium">Player</th>
                            @foreach ($buckets as $label)
                                <th scope="col" class="px-3 py-2 text-right font-medium">{{ $label }}</th>
                            @endforeach
                            <th scope="col" class="whitespace-nowrap px-3 py-2 text-right font-medium">Not priced</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ordered as $o)
                            <tr class="border-b border-neutral-800 last:border-b-0">
                                <th scope="row" class="px-3 py-2 text-left font-medium">{{ $o['build']['name'] }}</th>
                                @foreach (array_keys($buckets) as $bucket)
                                    <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">
                                        <div>{{ number_format($o['opening']['split'][$bucket]['metal']) }} metal</div>
                                        <div class="text-neutral-400">{{ number_format($o['opening']['split'][$bucket]['energy']) }} energy</div>
                                    </td>
                                @endforeach
                                <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums">{{ $o['opening']['unpriced'] === 1 ? '1 unit' : number_format($o['opening']['unpriced']).' units' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-neutral-400">The cost of what was ordered, not of what was built. A unit is not priced when the replay's summary gives it no cost.</p>
        </div>
        @endif

        @if ($ready !== null)
            {{-- One list at a time for every team, so the teams fit side by side. --}}
            <div role="group" aria-labelledby="replay-build-list" class="flex flex-col gap-1">
                <span id="replay-build-list" class="text-xs text-neutral-400">Show</span>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($lists as $key => $label)
                        <a href="{{ $href($given, $key) }}" @if ($list === $key) aria-current="true" @endif class="{{ $chip }} {{ $list === $key ? $chipOn : $chipOff }}">{{ $label }}</a>
                    @endforeach
                </div>
            </div>
        @endif
    @endif
@endif
    @if ($part !== 'top' && $anything)
        @if ($list === 'ready')
            <x-replays.build-axis id="replay-build-axis" :caption="$caption" :columns="$columns" :rows="ReplayPage::byMinute($byTeam('ready'))" cell="data-ready-team" :buildpics="$buildpics" />
        @else
            <x-replays.build-axis id="replay-build-axis" :caption="$caption" :columns="$columns" :rows="ReplayPage::byMinute($byTeam('opening'))" cell="data-order-team" :buildpics="$buildpics"
                foot-label="Ordered cost" :foot="array_column(array_map(fn ($o) => [$o['build']['team'], number_format($o['opening']['metal']).' metal and '.number_format($o['opening']['energy']).' energy'], $openings), 1, 0)" />
            @if ($shown !== null)
                <details class="flex flex-col gap-1 text-sm">
                    <summary class="w-fit cursor-pointer text-xs text-neutral-300">All orders</summary>
                    <x-replays.build-axis id="replay-build-axis-all" caption="All orders, whole match" :columns="array_map(fn ($c, $o) => ['note' => $o['all']['entries'] === [] ? 'No orders.' : null] + $c, $columns, $openings)" :rows="ReplayPage::byMinute($byTeam('all'))" cell="data-all-team" :buildpics="$buildpics" />
                </details>
            @endif
        @endif
    @endif
@if ($part === 'axis')
    @if ($anything)</div>@endif
@else
</section>
@endif
