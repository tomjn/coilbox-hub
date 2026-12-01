{{-- A player's replays, newest first, in the replay list's cards (#793). `maps` is ReplayList::maps for this page's replays. --}}
@props(['player', 'replays', 'maps', 'page', 'lastPage'])
@use('App\Support\Ui')
@php
    $base = '/players/'.$player->slug.'/'.$player->account_id;
    $href = fn (int $number) => $base.($number === 1 ? '' : '?page='.$number).'#player-replays';
@endphp
<section id="player-replays" class="flex scroll-mt-4 flex-col gap-6 border-t border-neutral-900 pt-6" aria-labelledby="player-replays-title">
    <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
        <h2 id="player-replays-title" class="text-xl font-semibold tracking-tight">Replays</h2>
        <a class="py-1 text-sm {{ Ui::LINK }}" href="/replays?server={{ $player->slug }}&amp;account={{ $player->account_id }}">Open in the replay list</a>
        <x-replays.show-results class="sm:ml-auto" />
    </div>

    @if ($replays === [])
        <p class="text-sm text-neutral-400">That page is past the last replay. <a class="{{ Ui::LINK }}" href="{{ $href(1) }}">Back to the first page</a></p>
    @else
        <ul class="grid grid-cols-[repeat(auto-fill,minmax(16rem,1fr))] gap-4">
            @foreach ($replays as $replay)
                <li><x-replays.card :replay="$replay" :map="$maps[$replay['map']] ?? null" /></li>
            @endforeach
        </ul>
        @if ($lastPage > 1)
            <x-replays.pages :page="$page" :last="$lastPage" :count="(int) $player->replays" :href="$href" />
        @endif
    @endif
</section>
