{{--
    Lines over time, drawn on the server like replays/chart. `series` is the
    shape of Usage::users and Usage::downloads. The legend repeats every line's
    name and latest value in text, so colour is never the only signal.
--}}
@props(['label', 'series'])
@use('App\Support\Dates')
@php
    $width = 320;
    $height = 140;
    // Each is at least 3:1 against the page's dark card (#1b1b1f or darker).
    $palette = ['#60a5fa', '#fbbf24', '#34d399', '#f472b6', '#a78bfa', '#22d3ee'];
    $other = '#a3a3a3';
    $starts = $series['starts'];
    $last = max(1, count($starts) - 1);
    $peak = 1;
    foreach ($series['lines'] as $l) {
        $peak = max($peak, ...$l['values']);
    }
    $lines = [];
    $next = 0;
    foreach ($series['lines'] as $l) {
        $colour = $l['name'] === 'other' ? $other : $palette[$next++ % count($palette)];
        $points = implode(' ', array_map(
            fn ($n, $at) => round($at / $last * $width, 1).','.round($height - $n / $peak * $height, 1),
            $l['values'],
            array_keys($l['values']),
        ));
        $lines[] = ['text' => $l['name'].' '.number_format((int) end($l['values'])), 'colour' => $colour, 'points' => $points];
    }
    $latest = $lines === [] ? 'no data in this period' : implode(', ', array_column($lines, 'text'));
@endphp
<figure class="flex flex-col gap-1.5 rounded-lg border border-neutral-800 bg-card p-3">
    <figcaption class="flex items-baseline justify-between gap-2 text-xs">
        <span class="font-medium">{{ $label }}</span>
        <span class="tabular-nums text-neutral-400">up to {{ number_format($peak) }}</span>
    </figcaption>
    <svg viewBox="0 0 {{ $width }} {{ $height }}" preserveAspectRatio="none" class="h-32 w-full overflow-visible" role="img" aria-label="{{ $label }}. Latest: {{ $latest }}.">
        <line x1="0" y1="{{ $height }}" x2="{{ $width }}" y2="{{ $height }}" stroke="rgb(64 64 64)" vector-effect="non-scaling-stroke" />
        <line x1="0" y1="0" x2="{{ $width }}" y2="0" stroke="rgb(38 38 38)" stroke-dasharray="3 3" vector-effect="non-scaling-stroke" />
        @foreach ($lines as $line)
            <polyline points="{{ $line['points'] }}" fill="none" stroke="{{ $line['colour'] }}" stroke-width="2" stroke-linejoin="round" vector-effect="non-scaling-stroke" />
        @endforeach
    </svg>
    <div class="flex justify-between text-[10px] tabular-nums text-neutral-400" aria-hidden="true">
        <span>{{ Dates::format($starts[0]) }}</span><span>{{ Dates::format($starts[$last]) }}</span>
    </div>
    @if ($lines === [])
        <p class="text-xs text-neutral-400">No downloads in this period.</p>
    @else
        <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-neutral-300">
            @foreach ($lines as $line)
                <li class="flex items-center gap-1.5">
                    <span class="inline-block h-0.5 w-4" style="background: {{ $line['colour'] }}" aria-hidden="true"></span>
                    <span class="tabular-nums">{{ $line['text'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</figure>
