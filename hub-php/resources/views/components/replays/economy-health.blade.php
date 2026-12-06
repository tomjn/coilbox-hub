{{--
    Where each player's economy let them down (#907), from the replay's match
    stats file through EconomyHealth: time stalled, resources lost to full
    storage, idle factory time and builders with no work, then a strip of the
    match with a bar for each stall and idle factory. A bar links to the map at
    its time. Nothing here shows who won, so it is not hidden with the result.
--}}
@props(['economy', 'base', 'duration'])
@use('App\Domain\Replays\EconomyHealth')
@use('App\Domain\Replays\ReplayPage')
@php
    $muted = 'text-neutral-400';
    $colours = ['metal' => '#94a3b8', 'energy' => '#facc15', 'factory' => '#f87171'];
    $percent = fn (float $share) => round($share * 100).'%';
    $barHref = fn (array $bar) => $base.'?'.http_build_query(array_merge(request()->query(), ['tab' => 'economy', 'minutes' => round($bar['time'] / 60, 2)])).'#replay-map';
@endphp
<section data-economy-health class="flex flex-col gap-3" aria-labelledby="replay-economy-health">
    <h2 id="replay-economy-health" class="text-sm font-medium">Stalls, waste and idle factories</h2>
    @foreach ($economy->sides() as $side)
        <section class="flex flex-col gap-2" @if ($side['name'] !== null) aria-label="{{ $side['name'] }}" @endif>
            @if ($side['name'] !== null)
                <h3 class="text-xs font-medium {{ $muted }}">{{ $side['name'] }}</h3>
            @endif
            <div class="grid gap-3">
                @foreach ($side['teams'] as $team)
                    <article data-economy-team="{{ $team['team'] }}" class="flex flex-col gap-3 rounded-lg border border-neutral-800 bg-card p-3">
                        <h4 class="flex items-center gap-1.5 text-sm font-medium"><span class="size-3 rounded-sm border border-neutral-700" style="background: {{ $team['colour'] ?? '#94a3b8' }}" aria-hidden="true"></span>{{ $team['name'] }}</h4>
                        <dl class="grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-3">
                            <div><dt class="text-xs {{ $muted }}">Stalled on metal</dt><dd data-figure="stall-metal" class="text-sm tabular-nums">{{ $team['stall'] === null ? 'Not recorded' : ReplayPage::duration($team['stall']['metal']) }}</dd></div>
                            <div><dt class="text-xs {{ $muted }}">Stalled on energy</dt><dd data-figure="stall-energy" class="text-sm tabular-nums">{{ $team['stall'] === null ? 'Not recorded' : ReplayPage::duration($team['stall']['energy']) }}</dd></div>
                            <div><dt class="text-xs {{ $muted }}">Idle factory time, all factories</dt><dd data-figure="idle-factory" class="text-sm tabular-nums">@if ($team['idleFactory'] === null)No factory @else{{ ReplayPage::duration($team['idleFactory']['seconds']) }} <span class="{{ $muted }}">({{ $percent($team['idleFactory']['share']) }} of factory time)</span>@endif</dd></div>
                            <div><dt class="text-xs {{ $muted }}">Metal lost to full storage</dt><dd data-figure="excess-metal" class="text-sm tabular-nums">{{ $team['excess'] === null ? 'Not recorded' : number_format($team['excess']['metal']) }}</dd></div>
                            <div><dt class="text-xs {{ $muted }}">Energy lost to full storage</dt><dd data-figure="excess-energy" class="text-sm tabular-nums">{{ $team['excess'] === null ? 'Not recorded' : number_format($team['excess']['energy']) }}</dd></div>
                            <div><dt class="text-xs {{ $muted }}">Idle builders, on average</dt><dd data-figure="idle-builders" class="text-sm tabular-nums">{{ $team['idleBuilders'] === null ? 'No builders' : $percent($team['idleBuilders']) }}</dd></div>
                        </dl>
                        <div class="flex flex-col gap-1">
                            @foreach (EconomyHealth::LANES as $lane => [, $label])
                                @continue($lane !== 'factory' && $team['stall'] === null)
                                <div data-lane="{{ $lane }}" class="flex items-center gap-2">
                                    <span class="w-20 shrink-0 text-[10px] {{ $muted }}" aria-hidden="true">{{ $label }}</span>
                                    <ul class="relative h-3 flex-1 rounded-sm bg-neutral-800" aria-label="{{ $team['name'] }}: {{ strtolower($label) }}{{ $team['bars'][$lane] === [] ? ', none' : '' }}">
                                        @foreach ($team['bars'][$lane] as $bar)
                                            <li class="contents"><a href="{{ $barHref($bar) }}" data-moment-seek data-frame="{{ $bar['frame'] }}" title="{{ $label }} from {{ ReplayPage::duration($bar['time']) }} to {{ ReplayPage::duration($bar['endTime']) }}" class="absolute inset-y-0 min-w-[3px] rounded-sm opacity-80 hover:opacity-100 focus-visible:opacity-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-white" style="left: {{ round($bar['at'] * 100, 3) }}%; width: {{ round($bar['width'] * 100, 3) }}%; background: {{ $colours[$lane] }}"><span class="sr-only">{{ $label }} from {{ ReplayPage::duration($bar['time']) }} to {{ ReplayPage::duration($bar['endTime']) }}</span></a></li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endforeach
                            <div class="flex justify-between pl-22 text-[10px] tabular-nums {{ $muted }}" aria-hidden="true">
                                <span>0:00</span><span>{{ ReplayPage::duration($duration) }}</span>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>
    @endforeach
</section>
