{{--
    ReplayBuildOrders and ReplayOpeningSplit: what each team ordered built,
    the opening up to a chosen minute and what it cost by kind of unit. The
    minute is a form field sent in the address, so it works without JavaScript.
    `buildpics` is each unit's buildpic address by unit name, where the game's
    catalogue has one. `ready` is each team's first finishes from an analysis
    (#804), null when the replay has none, cut at the same minute as the
    orders. `analysed` says whether the replay has an analysis at all.
--}}
@props(['builds', 'units', 'minutes', 'action', 'buildpics' => [], 'ready' => null, 'analysed' => false])
@use('App\Domain\Replays\ReplayPage')
@php
    $openings = array_map(fn ($b) => [
        'build' => $b,
        'opening' => ReplayPage::opening($b['orders'], $units, $minutes),
        'all' => ReplayPage::opening($b['orders'], $units, null),
        'ready' => array_map(
            fn ($e) => ['time' => ReplayPage::duration($e['seconds'])] + $e,
            array_values(array_filter($ready[$b['team']] ?? [], fn ($e) => $minutes === null || $e['seconds'] <= $minutes * 60)),
        ),
    ], array_values(array_filter($builds, fn ($b) => $b['orders'] !== [] || ($ready[$b['team']] ?? []) !== [])));
    // The cost table is about orders, so a team that gave none is not in it.
    $ordered = array_values(array_filter($openings, fn ($o) => $o['build']['orders'] !== []));
    $buckets = ['economy' => 'Economy', 'defence' => 'Defence', 'offence' => 'Offence', 'other' => 'Other', 'unclassified' => 'Unclassified'];
    $shown = $minutes === null ? null : rtrim(rtrim(number_format($minutes, 2, '.', ''), '0'), '.');
    $field = 'w-32 rounded-md border border-neutral-500 bg-card px-2 py-1.5 text-sm text-neutral-100 placeholder:text-neutral-400';
    $chip = 'inline-flex min-h-8 items-center rounded-full border px-3 text-sm transition-colors';
    $chipOff = 'border-neutral-800 text-neutral-300 hover:border-neutral-600 hover:text-neutral-100 active:border-neutral-500 active:text-neutral-100';
    $chipOn = 'border-neutral-200 bg-neutral-200 font-medium text-neutral-900';
    $presets = ['Whole match' => null, 'First 5 min' => 5.0, 'First 10 min' => 10.0, 'First 15 min' => 15.0];
    $presetHref = fn (?float $m) => $action.'?tab=builds'.($m === null ? '' : '&minutes='.(int) $m);
@endphp
<section class="flex flex-col gap-3">
    <h2 class="text-sm font-medium">Build orders</h2>
    @if ($ready === null)
        <p class="text-sm text-neutral-400">{{ $analysed ? 'Ready times have not been worked out for this replay yet.' : 'Ready times need an analysis of this replay.' }} The times below are when orders were given, not when anything was finished.</p>
    @else
        <p class="text-sm text-neutral-400">First finished is when each kind of building or unit was first ready, from the replay's analysis. Orders given is when it was asked for. Starting units are not listed, and neither is a unit the replay's summary does not name.</p>
    @endif
    @if ($openings === [])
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
                <label class="flex flex-col gap-1 text-xs text-neutral-400">
                    Or up to minute
                    <input type="text" inputmode="decimal" name="minutes" value="{{ $shown }}" placeholder="Whole match" class="{{ $field }}">
                </label>
                <button type="submit" class="{{ App\Support\Ui::button('ghost', 'md') }} min-h-9">Show</button>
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

        {{-- With ready times a card holds two lists, so it needs more width before another sits beside it. --}}
        <ul class="grid gap-3 {{ $ready === null ? 'grid-cols-[repeat(auto-fit,minmax(min(16rem,100%),1fr))]' : 'grid-cols-[repeat(auto-fit,minmax(min(30rem,100%),1fr))]' }}">
            @foreach ($openings as $o)
                <li class="@container flex min-w-0 flex-col gap-2 rounded-lg border border-neutral-800 bg-card p-3">
                    <h3 class="flex items-center gap-2 text-sm font-medium">
                        <span class="size-3 shrink-0 rounded-sm border border-neutral-700" style="background: {{ $o['build']['colour'] ?? 'transparent' }}" aria-hidden="true"></span>
                        <span class="min-w-0 break-words">{{ $o['build']['name'] }}</span>
                    </h3>
                    <div @class(['grid items-start gap-x-4 gap-y-3', '@md:grid-cols-2' => $ready !== null])>
                        @if ($ready !== null)
                            <div class="flex min-w-0 flex-col gap-2">
                                <h4 class="text-xs text-neutral-400">{{ $shown === null ? 'First finished' : 'First finished, first '.$shown.' min' }}</h4>
                                @if ($o['ready'] === [])
                                    <p class="text-sm text-neutral-400">{{ $shown === null ? 'Nothing finished.' : 'Nothing finished yet.' }}</p>
                                @else
                                    <x-replays.order-list data-ready-team="{{ $o['build']['team'] }}" :entries="$o['ready']" :buildpics="$buildpics" />
                                @endif
                            </div>
                        @endif
                        <div class="flex min-w-0 flex-col gap-2">
                            <h4 class="text-xs text-neutral-400">{{ $ready === null ? 'Opening' : 'Orders given' }}{{ $shown === null ? '' : ', first '.$shown.' min' }}</h4>
                            @if ($o['opening']['entries'] === [])
                                <p class="text-sm text-neutral-400">{{ $o['all']['entries'] === [] ? 'No orders.' : 'No orders yet.' }}</p>
                            @else
                                <x-replays.order-list :entries="$o['opening']['entries']" :buildpics="$buildpics" />
                            @endif
                            <p class="text-xs text-neutral-400">Ordered cost: {{ number_format($o['opening']['metal']) }} metal and {{ number_format($o['opening']['energy']) }} energy.</p>
                            @if ($shown !== null)
                                <details class="text-sm">
                                    <summary class="cursor-pointer text-xs text-neutral-300">All orders</summary>
                                    <x-replays.order-list class="mt-1" :entries="$o['all']['entries']" :buildpics="$buildpics" />
                                </details>
                            @endif
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
