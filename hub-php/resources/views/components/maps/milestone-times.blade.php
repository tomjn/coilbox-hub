{{--
    When teams reach each milestone on this map (#805), from analysed replays.
    `times` is MilestoneTimes::page, or null when the map has no replays. The
    narrowing form is a GET to the map's own page, so it works with scripting
    off. Figures follow the rule in App\Domain\Replays\Figures. Below them,
    the fastest players to one milestone (#807), with their own small form
    that keeps the narrowing above.
--}}
@props(['times', 'action', 'heat' => null])
@use('App\Domain\Replays\Figures')
@use('App\Domain\Replays\GameTotals')
@use('App\Domain\Replays\MilestoneTimes')
@use('App\Domain\Replays\ReplayPage')
@use('App\Support\Dates')
@use('App\Support\Ui')
@if ($times !== null)
    @php
        $control = Ui::FIELD;
        $label = 'text-sm font-medium text-neutral-200';
        $chevron = '<svg aria-hidden="true" viewBox="0 0 16 16" class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-neutral-400"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.5"></path></svg>';
        $chosen = $times['chosen'];
        $narrowed = array_filter($chosen, fn ($v) => $v !== null) !== [];
        $games = $times['milestones'] === [] ? 0 : $times['analysed'];
        $records = $times['records'];
    @endphp
    <div id="milestones" class="flex flex-col gap-4 scroll-mt-6">
        <h3 class="text-lg font-semibold tracking-tight">When milestones are reached</h3>
        <x-replays.worked-out :at="$times['worked_out_at']" />

        <form class="grid gap-3 sm:grid-cols-[repeat(3,minmax(0,1fr))_auto] sm:items-end" action="{{ $action }}#milestones">
            @if ($heat !== null)
                <input type="hidden" name="heat" value="{{ $heat }}">
            @endif
            @if ($records['milestone'] !== null)
                <input type="hidden" name="{{ MilestoneTimes::PARAMS['milestone'] }}" value="{{ $records['milestone'] }}">
            @endif
            @if ($records['alone'])
                <input type="hidden" name="{{ MilestoneTimes::PARAMS['alone'] }}" value="1">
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

        @if ($records['options'] !== [])
            <div id="milestone-records" class="flex flex-col gap-4 scroll-mt-6">
                <h3 class="text-lg font-semibold tracking-tight">Fastest players</h3>
                <form class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_auto_auto] sm:items-end" action="{{ $action }}#milestone-records">
                    @if ($heat !== null)
                        <input type="hidden" name="heat" value="{{ $heat }}">
                    @endif
                    @foreach (['area', 'size', 'faction'] as $key)
                        @if ($chosen[$key] !== null)
                            <input type="hidden" name="{{ MilestoneTimes::PARAMS[$key] }}" value="{{ $chosen[$key] }}">
                        @endif
                    @endforeach
                    <div class="flex flex-col gap-1.5">
                        <label for="ms-for" class="{{ $label }}">Milestone</label>
                        <div class="relative">
                            <select id="ms-for" name="{{ MilestoneTimes::PARAMS['milestone'] }}" class="{{ $control }} min-h-9 appearance-none pr-9">
                                @foreach ($records['options'] as $key => $name)
                                    <option value="{{ $key }}" @selected($records['milestone'] === (string) $key)>{{ $name }}</option>
                                @endforeach
                            </select>{!! $chevron !!}
                        </div>
                    </div>
                    <label class="inline-flex min-h-9 cursor-pointer items-center gap-2 text-sm text-neutral-300">
                        <input type="checkbox" class="size-4 accent-amber-500" name="{{ MilestoneTimes::PARAMS['alone'] }}" value="1" @checked($records['alone'])>
                        Hide times reached with help
                    </label>
                    <button type="submit" class="{{ Ui::button('ghost', 'base', 'min-h-9') }}">Show players</button>
                </form>
                <x-replays.figures :games="$games" :listed="$times['listed']">
                    @if ($records['rows'] === [])
                        <p class="text-sm text-neutral-100">{{ $records['alone'] ? 'Nobody reached this milestone without help in these replays.' : 'Nobody reached this milestone in these replays.' }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead class="text-neutral-400">
                                    <tr class="border-b border-neutral-800">
                                        <th scope="col" class="py-2 pr-4 font-normal">Place</th>
                                        <th scope="col" class="py-2 pr-4 font-normal">Time</th>
                                        <th scope="col" class="py-2 pr-4 font-normal">Player</th>
                                        <th scope="col" class="py-2 pr-4 font-normal">Replay</th>
                                        <th scope="col" class="py-2 font-normal">Help</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($records['rows'] as $i => $row)
                                        <tr class="border-b border-neutral-900" data-record>
                                            <td class="py-2 pr-4 tabular-nums text-neutral-400">{{ $i + 1 }}</td>
                                            <td class="py-2 pr-4 tabular-nums text-neutral-100">{{ ReplayPage::duration($row['seconds']) }}</td>
                                            <th scope="row" class="py-2 pr-4 font-normal text-neutral-100">
                                                @if ($row['href'] !== null)
                                                    <a class="{{ Ui::LINK }}" href="{{ $row['href'] }}">{{ $row['name'] }}</a>
                                                @else
                                                    {{ $row['name'] }}
                                                @endif
                                            </th>
                                            <td class="py-2 pr-4 whitespace-nowrap"><a class="{{ Ui::LINK }}" href="/replays/{{ $row['game_id'] }}">@if ($row['played_at'] !== ''){{ Dates::format($row['played_at']) }}@else Replay @endif</a></td>
                                            <td class="py-2 text-neutral-100">{{ $row['helped'] ? 'Given units or resources' : 'None' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                    <x-slot:note>Each player appears once, with their fastest replay. Players on one team share its time. A player with no known account is listed for each replay they played. Help means another team gave the player's team units or resources before the time. Resources are read from statistics the replay records at intervals, so a gift up to one interval after the time can count as help too.</x-slot:note>
                </x-replays.figures>
            </div>
        @endif
    </div>
@endif
