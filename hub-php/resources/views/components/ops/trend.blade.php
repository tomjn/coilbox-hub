{{--
    Stacked layers over time, drawn on the server like replays/chart. `series`
    is the shape of Usage::users and Usage::downloads. Its first line is the
    bottom layer, and the top edge is the total. The legend repeats every
    layer's name and latest value in text, so colour is never the only signal.
--}}
@props(['label', 'series', 'colours' => [], 'empty' => 'No downloads in this period.'])
@use('App\Support\Dates')
@php
    $width = 320;
    $height = 140;
    // `colours` maps a line's name to its colour, shared by the page's charts.
    $other = '#a3a3a3';
    $starts = $series['starts'];
    $last = max(1, count($starts) - 1);
    $peak = max(1, ...$series['total']);
    $edge = function (array $values) use ($last, $width, $height, $peak) {
        // One point has no width, so repeat it to draw a flat layer across the chart.
        $values = count($values) === 1 ? [$values[0], $values[0]] : $values;

        return array_map(
            fn ($n, $at) => round($at / $last * $width, 1).','.round($height - $n / $peak * $height, 1),
            $values,
            array_keys($values),
        );
    };
    $below = array_fill(0, count($starts), 0);
    $lines = [];
    foreach ($series['lines'] as $l) {
        $colour = $colours[$l['name']] ?? $other;
        $top = array_map(fn ($n, $under) => $n + $under, $l['values'], $below);
        $points = implode(' ', [...$edge($top), ...array_reverse($edge($below))]);
        $below = $top;
        $lines[] = ['text' => $l['name'].' '.number_format((int) end($l['values'])), 'colour' => $colour, 'points' => $points];
    }
    $latest = $lines === [] ? 'no data in this period' : implode(', ', array_column($lines, 'text'));
    // What resources/js/ops/trend.ts shows in the tooltip at each point.
    $trend = [
        'dates' => array_map(fn ($start) => Dates::format($start), $starts),
        'peak' => $peak,
        'lines' => array_map(fn ($l) => [
            'name' => $l['name'],
            'colour' => $colours[$l['name']] ?? $other,
            'values' => array_map('intval', array_values($l['values'])),
        ], $series['lines']),
        'total' => count($series['lines']) > 1 ? array_map('intval', array_values($series['total'])) : null,
    ];
@endphp
@once
    @push('scripts')
        @vite('resources/js/ops/trend.ts')
    @endpush
@endonce
<figure class="flex flex-col gap-1.5 rounded-lg border border-neutral-800 bg-card p-3" data-trend="{{ json_encode($trend) }}">
    <figcaption class="flex items-baseline justify-between gap-2 text-xs">
        <span class="font-medium">{{ $label }}</span>
        @if ($series['lines'] !== [])
            <span class="tabular-nums text-neutral-400">up to {{ number_format($peak) }}</span>
        @endif
    </figcaption>
    {{-- Hover, or focus and use the arrow keys, to read each point. The script draws the crosshair, dots and tooltip in here. --}}
    <div class="relative rounded-sm focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-neutral-300 {{ $lines === [] ? '' : 'cursor-crosshair' }}" data-trend-plot @if ($lines !== []) tabindex="0" role="group" aria-label="{{ $label }}. Use the arrow keys to read each point." @endif>
        <svg viewBox="0 0 {{ $width }} {{ $height }}" preserveAspectRatio="none" class="block h-44 w-full overflow-visible" role="img" aria-label="{{ $label }}. Latest: {{ $latest }}.">
            <line x1="0" y1="0" x2="{{ $width }}" y2="0" stroke="rgb(38 38 38)" stroke-dasharray="3 3" vector-effect="non-scaling-stroke" />
            @foreach ($lines as $line)
                {{-- An outline in the page's colour leaves a thin gap between layers. --}}
                <polygon points="{{ $line['points'] }}" fill="{{ $line['colour'] }}" stroke="var(--background)" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
            @endforeach
            <line x1="0" y1="{{ $height }}" x2="{{ $width }}" y2="{{ $height }}" stroke="rgb(64 64 64)" vector-effect="non-scaling-stroke" />
        </svg>
        <div class="pointer-events-none absolute top-0 z-10 hidden w-max max-w-56 rounded-md border border-neutral-700 bg-neutral-900 px-2.5 py-2 text-xs text-neutral-300 shadow-lg" data-trend-tip aria-live="polite"></div>
    </div>
    <div class="flex justify-between text-[10px] tabular-nums text-neutral-400" aria-hidden="true">
        <span>{{ Dates::format($starts[0]) }}</span><span>{{ Dates::format(end($starts)) }}</span>
    </div>
    @if ($lines === [])
        <p class="text-xs text-neutral-400">{{ $empty }}</p>
    @else
        <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-neutral-300">
            @foreach ($lines as $line)
                <li class="flex items-center gap-1.5">
                    <span class="inline-block size-2.5 rounded-xs" style="background: {{ $line['colour'] }}" aria-hidden="true"></span>
                    <span class="tabular-nums">{{ $line['text'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</figure>
