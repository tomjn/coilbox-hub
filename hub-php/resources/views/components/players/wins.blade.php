{{-- A player's games and wins by game, team size and faction (#793). `figures` is PlayerPage::figures. --}}
@props(['figures', 'workedOut'])
@php
    $unknown = $figures['unknown_factions'];
@endphp
<section class="flex flex-col gap-6 border-t border-neutral-900 pt-6" aria-labelledby="player-wins">
    <div class="flex flex-col gap-2">
        <h2 id="player-wins" class="text-xl font-semibold tracking-tight">Wins</h2>
        <x-replays.worked-out :at="$workedOut" />
    </div>

    <div class="grid items-start gap-8 md:grid-cols-2">
        <x-replays.figures title="By game" :games="$figures['replays']">
            <x-players.record-table :rows="$figures['games']" label="Game" />
            <x-slot:note>A match nobody won is not counted in a win rate.</x-slot:note>
        </x-replays.figures>

        <x-replays.figures title="By team size" :games="$figures['replays']">
            <x-players.record-table :rows="$figures['sizes']" label="Size" />
            <x-slot:note>AIs count towards a team&rsquo;s size.</x-slot:note>
        </x-replays.figures>
    </div>

    <x-replays.figures title="By faction" :games="array_sum(array_column($figures['factions'], 'replays'))">
        <x-players.record-table :rows="$figures['factions']" label="Faction" />
        <x-slot:note>@if ($unknown > 0){{ $unknown === 1 ? '1 replay had no known faction and is left out.' : number_format($unknown).' replays had no known faction and are left out.' }}@endif</x-slot:note>
    </x-replays.figures>
</section>
