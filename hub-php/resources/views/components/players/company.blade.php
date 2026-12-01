{{--
    The players a player most often played with, on the same ally team, and
    against (#794), with the page player's wins in those replays. `figures` is
    PlayerPage::figures.
--}}
@props(['player', 'figures', 'workedOut'])
<section class="flex flex-col gap-6 border-t border-neutral-900 pt-6" aria-labelledby="player-company">
    <div class="flex flex-col gap-2">
        <h2 id="player-company" class="text-xl font-semibold tracking-tight">Played with and against</h2>
        <x-replays.worked-out :at="$workedOut" />
    </div>

    <div class="grid items-start gap-8 md:grid-cols-2">
        @foreach (['with' => 'Played with', 'against' => 'Played against'] as $side => $title)
            @php($shown = count($figures[$side]))
            <x-replays.figures :title="$title" :games="$figures[$side.'_games']">
                <x-players.record-table :rows="$figures[$side]" label="Player" />
                <x-slot:note>@if ($shown > 0)@if ($figures[$side.'_count'] > $shown)Showing {{ $shown }} of {{ number_format($figures[$side.'_count']) }} players. @endif
                    Won is {{ $player->name }}&rsquo;s own record in those replays.@endif</x-slot:note>
            </x-replays.figures>
        @endforeach
    </div>
</section>
