{{--
    A player's usual time to each milestone on their most played maps, beside
    everyone's time on that map (#806). `figures` is PlayerPage::figures. Only
    the player's analysed replays count, and the section says how many that is.
--}}
@props(['figures', 'workedOut'])
@use('App\Domain\Replays\Figures')
@use('App\Domain\Replays\MilestoneTimes')
@use('App\Domain\Replays\ReplayPage')
@php
    $milestones = $figures['milestones'];
    $games = $milestones['groups'] === [] ? 0 : $milestones['analysed'];
    // Everyone's times change when anybody's replay on the map does, so the section is as old as its newest figure.
    $at = collect([$workedOut, Figures::latest(MilestoneTimes::KIND, $milestones['maps'])])->filter()
        ->sortBy(fn ($time) => \Illuminate\Support\Carbon::parse($time, 'UTC')->getTimestamp())->last();
    if ($games > 0) {
        $note = "A time is when a team first finished any unit of that milestone, counted from the start of the match. A player's time is their team's time, so teammates share it. Middle times count only the replays where the milestone was built. Everyone's is the middle time of all teams on the map, as on the map's page.";
    } elseif ($milestones['analysed'] > 0) {
        $note = 'The catalogue has no milestones for the games in their analysed replays, or those replays name no map.';
    } elseif ($milestones['replays'] === 1) {
        $note = 'Their 1 replay has no analysis.';
    } else {
        $note = 'None of their '.number_format($milestones['replays']).' replays has an analysis.';
    }
@endphp
<section class="flex flex-col gap-6 border-t border-neutral-900 pt-6" aria-labelledby="player-milestones">
    <div class="flex flex-col gap-2">
        <h2 id="player-milestones" class="text-xl font-semibold tracking-tight">Usual milestone times</h2>
        <x-replays.worked-out :at="$at" />
        @if ($milestones['map_count'] > count($milestones['groups']))
            <p class="text-sm text-neutral-400">The {{ count($milestones['groups']) }} most played of {{ number_format($milestones['map_count']) }} combinations of game and map.</p>
        @endif
    </div>

    <x-replays.figures :games="$games" :listed="$milestones['replays']">
        <ul class="flex flex-col gap-6">
            @foreach ($milestones['groups'] as $group)
                <li class="flex min-w-0 flex-col gap-3 rounded-md border border-neutral-800 bg-card p-3">
                    <h3 class="text-sm font-medium break-words">{{ $group['game'] }} on {{ $group['map'] }} <span class="font-normal text-neutral-400">({{ Figures::replays($group['replays']) }})</span></h3>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="text-neutral-400">
                                <tr class="border-b border-neutral-800">
                                    <th scope="col" class="py-2 pr-4 font-normal">Milestone</th>
                                    <th scope="col" class="py-2 pr-4 font-normal">Their middle time</th>
                                    <th scope="col" class="py-2 pr-4 font-normal">Built in</th>
                                    <th scope="col" class="py-2 font-normal">Everyone's middle time</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($group['milestones'] as $milestone)
                                    <tr class="border-b border-neutral-900">
                                        <th scope="row" class="py-2 pr-4 font-normal text-neutral-100">{{ $milestone['label'] }}</th>
                                        <td class="py-2 pr-4 tabular-nums {{ $milestone['theirs'] === null ? 'text-neutral-400' : 'text-neutral-100' }}">{{ $milestone['theirs'] === null ? 'Not built' : ReplayPage::duration($milestone['theirs']['middle']) }}</td>
                                        <td class="py-2 pr-4 tabular-nums whitespace-nowrap text-neutral-100">{{ number_format($milestone['built']) }} of {{ Figures::replays($milestone['replays']) }}</td>
                                        <td class="py-2 tabular-nums {{ $milestone['everyone'] === null ? 'text-neutral-400' : 'text-neutral-100' }}">{{ $milestone['everyone'] === null ? 'Not built' : ReplayPage::duration($milestone['everyone']['middle']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </li>
            @endforeach
        </ul>
        <x-slot:note>{{ $note }}</x-slot:note>
    </x-replays.figures>
</section>
