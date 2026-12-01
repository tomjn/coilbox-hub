{{--
    How much a player played (#793): games, time, dates, games per week and
    the other names they were seen under. `figures` is PlayerPage::figures and
    follows the rule in App\Domain\Replays\Figures.
--}}
@props(['figures', 'workedOut'])
@use('App\Domain\Replays\Figures')
@use('App\Domain\Replays\ReplayPage')
@use('App\Support\Dates')
@php
    $term = 'text-sm uppercase tracking-wide text-neutral-400';
    $value = 'text-sm text-neutral-100';
    $busiest = max(1, ...array_column($figures['weeks'], 'replays'));
@endphp
<section class="flex flex-col gap-6" aria-labelledby="player-games">
    <div class="flex flex-col gap-2">
        <h2 id="player-games" class="text-xl font-semibold tracking-tight">Games</h2>
        <x-replays.worked-out :at="$workedOut" />
    </div>

    <x-replays.figures :games="$figures['replays']">
        <dl class="grid grid-cols-2 gap-6 sm:grid-cols-4">
            <div class="flex flex-col gap-1"><dt class="{{ $term }}">Games</dt><dd class="{{ $value }}">{{ number_format($figures['replays']) }}</dd></div>
            <div class="flex flex-col gap-1"><dt class="{{ $term }}">Time played</dt><dd class="{{ $value }}">{{ ReplayPage::duration($figures['time']) }}</dd></div>
            <div class="flex flex-col gap-1"><dt class="{{ $term }}">First game</dt><dd class="{{ $value }}"><x-ui.date-time :value="$figures['first']" /></dd></div>
            <div class="flex flex-col gap-1"><dt class="{{ $term }}">Last game</dt><dd class="{{ $value }}"><x-ui.date-time :value="$figures['last']" /></dd></div>
        </dl>
    </x-replays.figures>

    <div class="grid items-start gap-8 md:grid-cols-2">
        <x-replays.figures title="Games per week" :games="array_sum(array_column($figures['weeks'], 'replays'))">
            <table class="w-full text-sm">
                <thead class="sr-only"><tr><th scope="col">Week from</th><th scope="col">Games</th></tr></thead>
                <tbody>
                    @foreach ($figures['weeks'] as $week)
                        <tr class="border-b border-neutral-900">
                            <th scope="row" class="w-20 py-1 pr-4 text-left font-normal whitespace-nowrap text-neutral-400">{{ \Illuminate\Support\Str::beforeLast(Dates::format($week['from']), ' ') }}</th>
                            <td class="py-1">
                                <div class="flex items-center gap-2">
                                    @if ($week['replays'] > 0)
                                        <span class="h-2 rounded-sm bg-amber-500" style="width: {{ round($week['replays'] / $busiest * 80, 2) }}%" aria-hidden="true"></span>
                                        <span class="tabular-nums text-neutral-100">{{ number_format($week['replays']) }}</span>
                                    @else
                                        <span class="text-neutral-500">{{ Figures::NONE }}</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <x-slot:note>The last {{ count($figures['weeks']) }} weeks, each starting on a Monday in UTC.</x-slot:note>
        </x-replays.figures>

        @if ($figures['names'] !== [])
            <x-replays.figures title="Other names" :games="array_sum(array_column($figures['names'], 'replays'))">
                <ul class="flex flex-col text-sm">
                    @foreach ($figures['names'] as $name)
                        <li class="flex flex-wrap justify-between gap-x-4 border-b border-neutral-900 py-2">
                            <span class="min-w-0 break-words text-neutral-100">{{ $name['name'] }}</span>
                            <span class="text-neutral-400">{{ Dates::format($name['first_seen']) }} to {{ Dates::format($name['last_seen']) }}, {{ Figures::replays($name['replays']) }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-replays.figures>
        @endif
    </div>
</section>
