{{--
    Which side was ahead over the match (#915), from the replay's match stats
    file through Advantage: each side's share stacked over time, with the key
    moments marked. The `advantage` query parameter chooses the share, so the
    switch works without JavaScript. A share chart shows who won at a glance,
    so all of it hides until the reader ticks "Show who won".
--}}
@props(['advantage', 'choice', 'base', 'duration'])
@use('App\Domain\Replays\Advantage')
@use('App\Domain\Replays\ReplayPage')
@php
    $muted = 'text-neutral-400';
    $width = 320;
    $height = 140;
    [, $label] = Advantage::CHOICES[$choice];
    $sides = $advantage->sides();
    $bands = $advantage->bands($choice, $width, $height);
    $moments = $advantage->moments();
    $choiceHref = fn (string $c) => $base.'?'.http_build_query(array_merge(request()->query(), ['tab' => 'economy', 'advantage' => $c]));
    $percent = fn (int $share) => rtrim(rtrim(number_format($share / 100, 1), '0'), '.');
    // A key moment in a battle links to the battle, and any other to the map at its time.
    $momentHref = fn (array $m) => $m['battle'] !== null
        ? $base.'?'.http_build_query(['tab' => 'battles', 'minutes' => round($m['time'] / 60, 2)]).'#battle-'.($m['battle'] + 1)
        : $base.'?'.http_build_query(['tab' => 'economy', 'advantage' => $choice, 'minutes' => round($m['time'] / 60, 2)]).'#replay-map';
    // Marks close together on the chart take separate rows, so their numbers do not overlap.
    $rows = [];
    $lastAt = [];
    foreach ($moments as $i => $m) {
        $row = 0;
        while (isset($lastAt[$row]) && $m['at'] - $lastAt[$row] < 0.06) {
            $row++;
        }
        $rows[$i] = $row;
        $lastAt[$row] = $m['at'];
    }
    $markRows = $rows === [] ? 0 : max($rows) + 1;
@endphp
<section data-advantage class="flex flex-col gap-3" aria-labelledby="replay-advantage">
    <h2 id="replay-advantage" class="text-sm font-medium">Advantage</h2>
    @if (! $advantage->analysed())
        <p class="text-sm {{ $muted }}">This replay has not been analysed for advantage yet.</p>
    @else
        <p class="text-sm {{ $muted }} [body:has(#replays-show-results:checked)_&]:hidden">The advantage chart is hidden with the result, because it shows who won at a glance. <label for="replays-show-results" class="cursor-pointer text-neutral-300 underline underline-offset-4 hover:text-white">Show who won</label></p>
        <div data-advantage-chart class="hidden flex-col gap-3 [body:has(#replays-show-results:checked)_&]:flex">
            <nav aria-label="Share of">
                <ul class="flex w-fit flex-wrap gap-1 rounded-lg bg-neutral-900 p-1 text-xs">
                    @foreach (Advantage::CHOICES as $key => [, $name])
                        <li><a href="{{ $choiceHref($key) }}" @if ($choice === $key) aria-current="true" @endif class="block rounded-md px-2.5 py-1 transition-colors {{ $choice === $key ? 'bg-neutral-700 text-white' : $muted.' hover:text-neutral-100 active:text-neutral-100' }}">{{ $name }}</a></li>
                    @endforeach
                </ul>
            </nav>
            <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs {{ $muted }}" aria-label="Sides">
                @foreach ($sides as $side)
                    <li class="flex items-center gap-1.5"><span class="size-3 rounded-sm border border-neutral-700" style="background: {{ $side['colour'] }}" aria-hidden="true"></span>{{ $side['name'] }}: {{ implode(', ', array_column($side['teams'], 'name')) }}</li>
                @endforeach
            </ul>
            @if ($bands === null)
                <p class="text-sm {{ $muted }}">This replay's track has no team numbers, so each side's share of {{ strtolower($label) }} is not known. Army and economy value are.</p>
            @else
                @php
                    $last = array_map(fn ($band) => end($band), $bands);
                    $finals = array_map(fn ($side, $point) => $side['name'].' '.$percent((int) round(($point[2] - $point[1]) / $height * 10000)).'%', $sides, $last);
                @endphp
                <figure class="flex flex-col gap-1.5 rounded-lg border border-neutral-800 bg-card p-3">
                    <figcaption class="text-xs font-medium">Share of {{ strtolower($label) }}</figcaption>
                    @if ($moments !== [])
                        {{-- Numbers for mouse and touch. The list below holds the same links for keyboards and screen readers. --}}
                        <div class="relative" style="height: {{ $markRows * 1.5 }}rem" aria-hidden="true">
                            @foreach ($moments as $i => $m)
                                <a href="{{ $momentHref($m) }}" tabindex="-1" @if ($m['battle'] === null) data-moment-seek data-frame="{{ $m['frame'] }}" @endif class="absolute flex size-6 -translate-x-1/2 items-center justify-center rounded-full border border-neutral-500 bg-neutral-900 text-[11px] tabular-nums text-neutral-100 hover:border-white" style="left: {{ round($m['at'] * 100, 2) }}%; top: {{ $rows[$i] * 1.5 }}rem">{{ $i + 1 }}</a>
                            @endforeach
                        </div>
                    @endif
                    <div class="relative">
                        <svg viewBox="0 0 {{ $width }} {{ $height }}" preserveAspectRatio="none" class="block h-36 w-full" role="img" aria-label="Each side's share of {{ strtolower($label) }} over the match, stacked to the whole. At the end: {{ implode(', ', $finals) }}.">
                            @foreach ($bands as $s => $band)
                                <polygon data-side="{{ $sides[$s]['side'] }}" points="{{ implode(' ', [...array_map(fn ($p) => $p[0].','.$p[1], $band), ...array_reverse(array_map(fn ($p) => $p[0].','.$p[2], $band))]) }}" fill="{{ $sides[$s]['colour'] }}" fill-opacity="0.85" />
                            @endforeach
                            <line x1="0" y1="{{ $height / 2 }}" x2="{{ $width }}" y2="{{ $height / 2 }}" stroke="rgb(10 10 10)" stroke-opacity="0.6" stroke-dasharray="4 4" vector-effect="non-scaling-stroke" />
                        </svg>
                        @foreach ($moments as $m)
                            <span class="pointer-events-none absolute inset-y-0 w-px -translate-x-1/2 bg-white/80 shadow-[0_0_0_1px_rgba(0,0,0,.4)]" style="left: {{ round($m['at'] * 100, 2) }}%" aria-hidden="true"></span>
                        @endforeach
                    </div>
                    <div class="flex justify-between text-[10px] tabular-nums {{ $muted }}" aria-hidden="true">
                        <span>0:00</span><span>{{ ReplayPage::duration($duration) }}</span>
                    </div>
                </figure>
            @endif
            @if ($moments === [])
                <p class="text-sm {{ $muted }}">Coilbox found no key moments in this match.</p>
            @else
                <section class="flex flex-col gap-1.5" aria-labelledby="replay-key-moments">
                    <h3 id="replay-key-moments" class="text-xs font-medium {{ $muted }}">Key moments</h3>
                    <ol class="flex flex-col gap-1 text-sm">
                        @foreach ($moments as $i => $m)
                            <li data-moment="{{ $i }}" class="flex flex-wrap items-baseline gap-x-2">
                                <span class="flex size-5 shrink-0 items-center justify-center self-center rounded-full border border-neutral-600 text-[11px] tabular-nums {{ $muted }}" aria-hidden="true">{{ $i + 1 }}</span>
                                <a href="{{ $momentHref($m) }}" @if ($m['battle'] === null) data-moment-seek data-frame="{{ $m['frame'] }}" @endif class="tabular-nums underline underline-offset-4 hover:text-white active:text-white">{{ ReplayPage::duration($m['time']) }}@if ($m['battle'] !== null), battle {{ $m['battle'] + 1 }}@endif</a>
                                <span class="{{ $muted }}">{{ $m['name'] }}'s share of army value rose {{ $percent($m['swing']) }} points from <span class="tabular-nums">{{ ReplayPage::duration($m['startTime']) }}</span> to <span class="tabular-nums">{{ ReplayPage::duration($m['endTime']) }}</span></span>
                            </li>
                        @endforeach
                    </ol>
                </section>
            @endif
            <p class="text-xs {{ $muted }}">Each side's part of what all sides had, every {{ $advantage->stepSeconds() }} seconds. Army value is the metal of finished, living fighting units, moving and fixed, and economy value the same for economy buildings. Income is each side's metal or energy income at the time. A key moment is where one side's share of army value rose most over {{ $advantage->stretchSeconds() }} seconds. Its mark is at the sample where the share rose fastest, and its link goes to the battle being fought then, or to the map at that time.</p>
        </div>
    @endif
</section>
