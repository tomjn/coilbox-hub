{{--
    The fights of the match (#914), from the replay's match stats file
    through Battles. One card for each battle in time order, with its sides'
    losses, and what each side brought and lost by unit type under a
    disclosure. Each battle's link opens the tab at its minute, and with
    JavaScript battles.ts moves the unit map there instead. Which side lost
    less in the match's last battle hides with the result.
--}}
@props(['battles', 'figures', 'base', 'buildpics' => [], 'unitNames' => []])
@use('App\Domain\Replays\Battles')
@use('App\Domain\Replays\ReplayPage')
@php
    $list = $battles->list();
    $names = $battles->names();
    $rules = $figures->stats()->battleRules() ?? [];
    $margin = (int) ($rules['margin'] ?? 0);
    $presence = (int) round(($rules['presenceFrames'] ?? 0) / max(1, $figures->framesPerSecond()));
    $last = count($list) - 1;
    $sideName = fn (int $side) => $side === Battles::NO_SIDE ? 'Unassigned' : 'Team '.($side + 1);
    $muted = 'text-neutral-400';
@endphp
<section data-battles class="flex flex-col gap-3">
    <h2 class="text-sm font-medium">Battles</h2>
    @if (! $battles->analysed())
        <p class="text-sm {{ $muted }}">This replay has not been analysed for battles yet.</p>
    @elseif ($list === [])
        <p class="text-sm {{ $muted }}">Coilbox found no battles in this match.</p>
    @else
        <ol class="flex flex-col gap-2">
            @foreach ($list as $i => $battle)
                @php
                    $minutes = round($battle['time'] / 60, 2);
                    $href = $base.'?'.http_build_query(['tab' => 'battles', 'minutes' => $minutes]).'#replay-map';
                @endphp
                <li data-battle="{{ $i }}" id="battle-{{ $i + 1 }}" class="flex scroll-mt-4 flex-col gap-2 rounded-lg border border-neutral-800 bg-card p-3">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                        <h3 class="text-sm font-medium"><a href="{{ $href }}" data-battle-seek data-frame="{{ $battle['start'] }}" data-box="{{ implode(',', $battle['box']) }}" data-margin="{{ $margin }}" class="underline underline-offset-4 hover:text-white active:text-white">Battle {{ $i + 1 }} at <span class="tabular-nums">{{ ReplayPage::duration($battle['time']) }}</span></a></h3>
                        <span class="text-xs {{ $muted }}">Lasted <span class="tabular-nums">{{ ReplayPage::duration($battle['length']) }}</span></span>
                    </div>
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs {{ $muted }}">
                            <tr>
                                <th scope="col" class="py-1 pr-3 font-normal">Side</th>
                                <th scope="col" class="py-1 pr-3 text-right font-normal">Units lost</th>
                                <th scope="col" class="py-1 pr-3 text-right font-normal">Value lost</th>
                                <th scope="col" class="py-1 text-right font-normal">Units there</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($battle['sides'] as $side => $entry)
                                <tr class="border-t border-neutral-800">
                                    <th scope="row" class="py-1.5 pr-3 font-normal">
                                        <span class="text-xs {{ $muted }}">{{ $sideName($side) }}</span>
                                        <span class="flex flex-wrap gap-x-2">
                                            @foreach ($entry['teams'] as $team)
                                                <span class="flex min-w-0 items-center gap-1.5"><span class="size-2.5 shrink-0 rounded-sm" style="background: {{ $team['colour'] ?? '#94a3b8' }}"></span><span class="break-words">{{ $team['name'] }}</span></span>
                                            @endforeach
                                        </span>
                                    </th>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ number_format($entry['lost']) }}</td>
                                    <td class="py-1.5 pr-3 text-right tabular-nums">{{ ReplayPage::total($entry['lostMetal']) }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ number_format($entry['present']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @if ($battle['least'] !== null)
                        @if ($i === $last)
                            {{-- The last battle's outcome is often the match's, so it hides with the result. --}}
                            <p class="text-sm {{ $muted }} [body:has(#replays-show-results:checked)_&]:hidden">Who lost less in the last battle is hidden with the result. <label for="replays-show-results" class="cursor-pointer text-neutral-300 underline underline-offset-4 hover:text-white">Show who won</label></p>
                            <p class="hidden text-sm [body:has(#replays-show-results:checked)_&]:block"><span class="{{ $muted }}">Lost less:</span> {{ $sideName($battle['least']) }}</p>
                        @else
                            <p class="text-sm"><span class="{{ $muted }}">Lost less:</span> {{ $sideName($battle['least']) }}</p>
                        @endif
                    @endif
                    @if ($battle['wreckMetal'] !== null)
                        <p class="text-xs {{ $muted }}">Wrecks left in the area: <span class="tabular-nums text-neutral-200">{{ ReplayPage::total($battle['wreckMetal']) }}</span> metal</p>
                    @endif
                    <details class="text-sm">
                        <summary class="w-fit cursor-pointer text-neutral-300 underline-offset-4 hover:text-white hover:underline">Units by type</summary>
                        <div class="mt-2 flex flex-col gap-3">
                            @foreach ($battle['sides'] as $side => $entry)
                                <section class="flex flex-col gap-1.5">
                                    <h4 class="text-xs font-medium {{ $muted }}">{{ $sideName($side) }}</h4>
                                    <ul class="flex flex-wrap gap-1.5" aria-label="Units of {{ $sideName($side) }} in battle {{ $i + 1 }}">
                                        @foreach ($entry['types'] as $type => $tile)
                                            @php
                                                $name = $names[$type] ?? (string) $type;
                                                $label = $unitNames[$name] ?? $name;
                                            @endphp
                                            <li data-type="{{ $type }}" title="{{ $label }}" class="flex w-[4.5rem] flex-col items-center gap-0.5 rounded-md border border-neutral-800 bg-neutral-900/60 p-1 text-center">
                                                <span class="size-12 overflow-hidden rounded-sm bg-neutral-900">
                                                    @isset($buildpics[$name])
                                                        <img src="{{ $buildpics[$name] }}" alt="" width="48" height="48" loading="lazy" decoding="async" class="size-12 object-cover">
                                                    @endisset
                                                </span>
                                                <span class="line-clamp-2 w-full break-words text-[11px] leading-tight text-neutral-300">{{ $label }}</span>
                                                <span class="text-sm font-semibold tabular-nums"><span data-count="present">{{ $tile['present'] }}</span><span class="sr-only"> there</span></span>
                                                <span data-show="lost" class="text-[11px] leading-tight tabular-nums text-red-400" @if ($tile['lost'] === 0) hidden @endif>&minus;<span data-count="lost">{{ $tile['lost'] }}</span><span class="sr-only"> lost</span></span>
                                            </li>
                                        @endforeach
                                    </ul>
                                </section>
                            @endforeach
                        </div>
                    </details>
                </li>
            @endforeach
        </ol>
        <p class="text-xs {{ $muted }}">Coilbox finds a battle where kills and damage come close together in place and time. Values are in metal, and lost less means less metal lost. Units there are the units a side lost in the battle and the ones it had in the area {{ $presence > 0 ? 'for '.$presence.' '.($presence === 1 ? 'second' : 'seconds').' or more' : '' }}, so artillery and aircraft fighting from further away are not counted. On each tile the large number is how many were there, and red with a minus is how many were lost. A battle's link moves the map's clock to when it began and zooms to its area.</p>
    @endif
</section>
