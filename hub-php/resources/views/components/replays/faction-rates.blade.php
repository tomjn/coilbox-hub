{{--
    How each faction's players did, on a game's page and a map's. `rows` is
    GameTotals::factions, `games` the replays behind them and `unknown` the
    players of no known faction.
--}}
@props(['rows', 'games', 'unknown', 'title' => 'Win rate by faction'])
@use('App\Domain\Replays\Figures')
@php
    $num = 'py-2 pl-4 text-right whitespace-nowrap tabular-nums';
    $left = $unknown['players'] === 0 ? '' : ($unknown['players'] === 1 ? '1 player' : number_format($unknown['players']).' players')
        .' in '.Figures::replays($unknown['replays']).' had no known faction and '.($unknown['players'] === 1 ? 'is' : 'are').' left out.';
@endphp
<x-replays.figures :title="$title" :games="$rows === [] ? 0 : $games">
    <table class="w-full text-sm">
        <thead class="text-neutral-400"><tr class="border-b border-neutral-800"><th scope="col" class="py-2 pr-4 text-left font-normal">Faction</th><th scope="col" class="{{ $num }} font-normal">Players who won</th><th scope="col" class="{{ $num }} font-normal">Replays</th></tr></thead>
        <tbody>
            @foreach ($rows as $faction)
                <tr class="border-b border-neutral-900">
                    <th scope="row" class="py-2 pr-4 text-left font-normal break-words text-neutral-100">{{ $faction['name'] }}</th>
                    <td class="{{ $num }} text-neutral-100">{{ Figures::rate($faction['won'], $faction['decided']) }}</td>
                    <td class="{{ $num }} text-neutral-400">{{ number_format($faction['replays']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <x-slot:note>@if ($rows !== []) A player in a match nobody won is not counted in a win rate.@endif {{ $left }}</x-slot:note>
</x-replays.figures>
