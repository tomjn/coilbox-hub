{{--
    When teams reach each milestone on this map (#805), from analysed replays.
    `times` is MilestoneTimes::page, or null when the map has no replays. The
    narrowing form is a GET to the map's own page, so it works with scripting
    off. Figures follow the rule in App\Domain\Replays\Figures.
--}}
@props(['times', 'action', 'heat' => null])
@use('App\Domain\Replays\Figures')
@use('App\Domain\Replays\GameTotals')
@use('App\Domain\Replays\MilestoneTimes')
@use('App\Domain\Replays\ReplayPage')
@use('App\Support\Ui')
@if ($times !== null)
    @php
        $control = Ui::FIELD;
        $label = 'text-sm font-medium text-neutral-200';
        $chevron = '<svg aria-hidden="true" viewBox="0 0 16 16" class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-neutral-400"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.5"></path></svg>';
        $chosen = $times['chosen'];
        $narrowed = array_filter($chosen, fn ($v) => $v !== null) !== [];
        $games = $times['milestones'] === [] ? 0 : $times['analysed'];
    @endphp
    <div id="milestones" class="flex flex-col gap-4 scroll-mt-6">
        <h3 class="text-lg font-semibold tracking-tight">When milestones are reached</h3>
        <x-replays.worked-out :at="$times['worked_out_at']" />

        <form class="grid gap-3 sm:grid-cols-[repeat(3,minmax(0,1fr))_auto] sm:items-end" action="{{ $action }}#milestones">
            @if ($heat !== null)
                <input type="hidden" name="heat" value="{{ $heat }}">
            @endif
            <div class="flex flex-col gap-1.5">
                <label for="ms-area" class="{{ $label }}">Start area</label>
                <div class="relative">
                    <select id="ms-area" name="{{ MilestoneTimes::PARAMS['area'] }}" class="{{ $control }} min-h-9 appearance-none pr-9">
                        <option value="" @selected($chosen['area'] === null)>Any start area</option>
                        @foreach ($times['options']['area'] as $area)
                            <option value="{{ $area }}" @selected($chosen['area'] === $area)>Start area {{ $area }}</option>
                        @endforeach
                    </select>{!! $chevron !!}
                </div>
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="ms-size" class="{{ $label }}">Team size</label>
                <div class="relative">
                    <select id="ms-size" name="{{ MilestoneTimes::PARAMS['size'] }}" class="{{ $control }} min-h-9 appearance-none pr-9">
                        <option value="" @selected($chosen['size'] === null)>Any team size</option>
                        @foreach ($times['options']['size'] as $size)
                            <option value="{{ $size }}" @selected($chosen['size'] === $size)>{{ GameTotals::sizeLabel($size) }}</option>
                        @endforeach
                    </select>{!! $chevron !!}
                </div>
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="ms-faction" class="{{ $label }}">Faction</label>
                <div class="relative">
                    <select id="ms-faction" name="{{ MilestoneTimes::PARAMS['faction'] }}" class="{{ $control }} min-h-9 appearance-none pr-9">
                        <option value="" @selected($chosen['faction'] === null)>Any faction</option>
                        @foreach ($times['options']['faction'] as $value => $name)
                            <option value="{{ $value }}" @selected($chosen['faction'] === (string) $value)>{{ $name }}</option>
                        @endforeach
                    </select>{!! $chevron !!}
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="{{ Ui::button('ghost', 'base', 'min-h-9') }}">Show times</button>
                @if ($narrowed)
                    <a class="inline-flex min-h-9 items-center text-sm {{ Ui::LINK }}" href="{{ $action }}{{ $heat !== null ? '?heat='.rawurlencode($heat) : '' }}#milestones">Clear</a>
                @endif
            </div>
        </form>

        <x-replays.figures :games="$games" :listed="$times['listed']">
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="text-neutral-400">
                        <tr class="border-b border-neutral-800">
                            <th scope="col" class="py-2 pr-4 font-normal">Milestone</th>
                            <th scope="col" class="py-2 pr-4 font-normal">Middle time</th>
                            <th scope="col" class="py-2 pr-4 font-normal">Middle half</th>
                            <th scope="col" class="py-2 font-normal">Built by teams</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($times['milestones'] as $milestone)
                            <tr class="border-b border-neutral-900">
                                <th scope="row" class="py-2 pr-4 font-normal text-neutral-100">{{ $milestone['label'] }}</th>
                                @if ($milestone['spread'] === null)
                                    <td class="py-2 pr-4 text-neutral-400" colspan="2">Not built</td>
                                @else
                                    <td class="py-2 pr-4 tabular-nums text-neutral-100">{{ ReplayPage::duration($milestone['spread']['middle']) }}</td>
                                    <td class="py-2 pr-4 tabular-nums whitespace-nowrap text-neutral-100">{{ ReplayPage::duration($milestone['spread']['low']) }} to {{ ReplayPage::duration($milestone['spread']['high']) }}</td>
                                @endif
                                <td class="py-2 tabular-nums whitespace-nowrap text-neutral-100">{{ Figures::rate($milestone['built'], $milestone['teams']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-slot:note>A team's time is when it first finished any unit of that milestone, counted from the start of the match. Times count only the teams that built it. The middle half runs from a quarter of the way through those times to three quarters. Teams of human players only.</x-slot:note>
        </x-replays.figures>
        @if ($times['analysed'] > 0 && $times['milestones'] === [])
            <p class="text-sm text-neutral-400">The catalogue has no milestones for the games played in these replays.</p>
        @endif
    </div>
@endif
