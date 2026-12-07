{{--
    When each side first saw its enemies (#968), from the replay's match stats
    file through Scouting. Each time links to the page at that minute, and with
    JavaScript battles.ts moves the unit map there instead, viewed as the side.
--}}
@props(['sides', 'base', 'buildpics' => [], 'unitNames' => []])
@use('App\Domain\Replays\ReplayPage')
@php
    $muted = 'text-neutral-400';
    $link = fn (int $side, array $at, string $class = '') => '<a href="'.e($base.'?'.http_build_query(['minutes' => round($at['time'] / 60, 2), 'as' => $side + 1]).'#replay-map').'" data-moment-seek data-frame="'.$at['frame'].'" data-side="'.$side.'" class="tabular-nums underline underline-offset-4 hover:text-white active:text-white '.$class.'">'.ReplayPage::duration($at['time']).'</a>';
@endphp
<section data-scouting class="flex flex-col gap-2">
    <h2 class="text-sm font-medium">Scouting</h2>
    <div class="grid gap-3 sm:grid-cols-2">
        @foreach ($sides as $entry)
            <section class="flex min-w-0 flex-col gap-2 rounded-lg border border-neutral-800 bg-card p-3" aria-labelledby="scouting-{{ $entry['side'] }}">
                <h3 id="scouting-{{ $entry['side'] }}" class="flex flex-wrap items-center gap-x-2 text-sm font-medium">
                    Team {{ $entry['side'] + 1 }}
                    @foreach ($entry['teams'] as $team)
                        <span class="flex min-w-0 items-center gap-1.5 font-normal {{ $muted }}"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $team['colour'] ?? '#94a3b8' }}"></span><span class="break-words">{{ $team['name'] }}</span></span>
                    @endforeach
                </h3>
                @if ($entry['enemies'] !== [])
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs {{ $muted }}">
                            <tr>
                                <th scope="col" class="py-1 pr-3 font-normal">Enemy</th>
                                <th scope="col" class="py-1 pr-3 text-right font-normal">Start unit seen</th>
                                <th scope="col" class="py-1 text-right font-normal">First building seen</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($entry['enemies'] as $enemy)
                                <tr class="border-t border-neutral-800">
                                    <th scope="row" class="py-1.5 pr-3 font-normal"><span class="flex min-w-0 items-center gap-1.5"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $enemy['colour'] ?? '#94a3b8' }}"></span><span class="break-words">{{ $enemy['name'] }}</span></span></th>
                                    @foreach (['startUnit', 'building'] as $column)
                                        <td class="py-1.5 text-right {{ $column === 'startUnit' ? 'pr-3' : '' }}">@if ($enemy[$column] === null)<span class="{{ $muted }}">Never</span>@else{!! $link($entry['side'], $enemy[$column]) !!}@endif</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
                @if ($entry['types'] === [])
                    <p class="text-sm {{ $muted }}">Saw no enemy units.</p>
                @else
                    <ol class="flex flex-wrap gap-1.5" aria-label="Enemy units Team {{ $entry['side'] + 1 }} detected or saw, earliest first">
                        @foreach ($entry['types'] as $type)
                            @php($label = $unitNames[$type['name']] ?? $type['name'])
                            <li title="{{ $label }}" class="flex w-[4.5rem] flex-col items-center gap-0.5 rounded-md border border-neutral-800 bg-neutral-900/60 p-1 text-center">
                                <span class="size-12 overflow-hidden rounded-sm bg-neutral-900">
                                    @isset($buildpics[$type['name']])
                                        <img src="{{ $buildpics[$type['name']] }}" alt="" width="48" height="48" loading="lazy" decoding="async" class="size-12 object-cover">
                                    @endisset
                                </span>
                                <span class="line-clamp-2 w-full break-words text-[11px] leading-tight text-neutral-300">{{ $label }}</span>
                                @if ($type['detected'] !== null)
                                    <span class="text-[11px] leading-tight {{ $muted }}">Detected {!! $link($entry['side'], $type['detected']) !!}</span>
                                @endif
                                @if ($type['seen'] !== null)
                                    <span class="text-[11px] leading-tight {{ $muted }}">Seen {!! $link($entry['side'], $type['seen'], 'text-neutral-100') !!}</span>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>
        @endforeach
    </div>
</section>
