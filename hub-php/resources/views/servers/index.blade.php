@extends('layouts.app', [
    'title' => 'Lobby servers',
    'description' => 'The lobby servers the hub knows, the games played on them and how many replays and players each has.',
])
@use('App\Domain\Replays\Figures')
@use('App\Support\Ui')

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.05" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Lobby servers">Where people meet to play. The figures come from the <a class="{{ Ui::LINK }}" href="/replays">replays shared with the hub</a>, so they show what has been shared, not everything played.</x-ui.page-header>

        @if ($servers === [])
            <p class="{{ Ui::CARD }} text-sm text-neutral-400">No lobby server is listed yet.</p>
        @else
            <x-replays.worked-out :at="$workedOut" />
            <ul class="grid gap-4 md:grid-cols-2">
                @foreach ($servers as $s)
                    <li class="{{ Ui::CARD }} flex min-w-0 flex-col gap-4">
                        <h2 class="flex min-w-0 items-center gap-3 text-lg font-semibold">
                            <x-servers.icon :url="$s['icon']" :name="$s['name']" class="size-12" />
                            <a href="/servers/{{ $s['slug'] }}" class="{{ Ui::LINK }} min-w-0 break-words">{{ $s['name'] }}</a>
                        </h2>
                        <dl class="grid grid-cols-2 gap-3 text-sm">
                            <div>
                                <dt class="text-neutral-400">Replays</dt>
                                <dd class="text-neutral-100">{{ $s['replays'] === 0 ? Figures::NONE : Figures::replays($s['replays']) }}</dd>
                            </div>
                            <div>
                                <dt class="text-neutral-400">Players</dt>
                                <dd class="text-neutral-100">
                                    @if ($s['players'] === 0)
                                        {{ Figures::NONE }}
                                    @else
                                        {{ number_format($s['players']) }} {{ $s['players'] === 1 ? 'player' : 'players' }} {{ Figures::behind($s['player_replays']) }}
                                    @endif
                                </dd>
                            </div>
                            <div class="col-span-2">
                                <dt class="text-neutral-400">Games</dt>
                                <dd class="text-neutral-100">
                                    @if ($s['games'] === [])
                                        {{ Figures::NONE }}
                                    @else
                                        <x-servers.counts :rows="$s['games']" href="/games/" key-name="shortname" />
                                    @endif
                                </dd>
                            </div>
                        </dl>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</main>
@endsection
