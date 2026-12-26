@php
    $title = $replay['map_title'];
    $gameLine = trim($replay['game'].' '.$replay['game_version']);
@endphp
@extends('layouts.app', [
    'title' => 'Replay on '.$title,
    'description' => $gameLine.' on '.$title.', '.App\Domain\Replays\ReplayPage::duration($replay['duration']).'.',
])
@use('App\Domain\Replays\ReplayPage')
@use('App\Support\Dates')
@php
    $base = '/replays/'.$replay['game_id'];
    $card = 'rounded-lg border border-neutral-800 bg-card';
    $h2 = 'text-sm font-medium';
    $muted = 'text-neutral-400';
    $pill = 'rounded-full border border-neutral-800 px-2.5 py-0.5 text-xs text-neutral-400';
    $button = 'inline-flex min-h-9 items-center gap-2 rounded-md border border-neutral-700 px-3 py-1.5 text-sm text-neutral-200 transition-colors hover:border-neutral-500 hover:text-white active:border-neutral-400';
    $tabs = array_filter(ReplayPage::TABS, fn ($label, $key) => ($key !== 'economy' || $replay['history'] !== null || $hasStats) && (! in_array($key, ['armies', 'battles', 'units'], true) || $hasStats), ARRAY_FILTER_USE_BOTH);
    $tabHref = fn (string $key) => $key === 'summary' ? $base : $base.'?tab='.$key;
    $wideBuilds = $tab === 'builds' && count($replay['builds']) > 2;
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="flex flex-col gap-4 py-8">
    <div class="flex flex-col gap-4 {{ App\Support\Ui::PAGE_WIDE }}">
        {{-- The header: ReplayDetailPage's title block, with the downloads where Coilbox has Watch. --}}
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div class="flex min-w-0 flex-col gap-2">
                <x-ui.breadcrumb :crumbs="[['label' => 'Replays', 'href' => '/replays'], ['label' => $title]]" />
                <h1 class="break-words text-2xl font-semibold tracking-tight">{{ $title }}</h1>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <ul aria-label="Replay facts" class="flex flex-wrap gap-1.5">
                        @if ($replay['game_shortname'] !== null)
                            <li><a href="/games/{{ $replay['game_shortname'] }}" class="{{ $pill }} block underline-offset-4 transition-colors hover:border-neutral-600 hover:text-neutral-100 hover:underline active:text-neutral-100">{{ $gameLine }}</a></li>
                        @else
                            <li class="{{ $pill }}">{{ $gameLine }}</li>
                        @endif
                        <li class="{{ $pill }}">Engine {{ $replay['engine'] }}</li>
                        <li class="{{ $pill }}"><x-ui.date-time :value="$replay['started_at']" /></li>
                        <li class="{{ $pill }}"><span class="sr-only">Length </span>{{ ReplayPage::duration($replay['duration']) }}</li>
                        {{-- Who won stays hidden until the visitor ticks the box beside it, as on the list. --}}
                        <li class="hidden rounded-full border border-amber-500/40 px-2.5 py-0.5 text-xs text-amber-400 [body:has(#replays-show-results:checked)_&]:block">{{ $replay['result'] }}</li>
                    </ul>
                    <x-replays.show-results />
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @foreach ($replay['downloads']['tracks'] as $track)
                    <a href="{{ $track['url'] }}" class="{{ $button }}" rel="nofollow" download><x-icon name="download" class="size-4" />Download track</a>
                @endforeach
                @if ($replay['downloads']['replay'] !== null)
                    <a href="{{ $replay['downloads']['replay'] }}" class="{{ $button }} border-amber-500/60 bg-amber-400 font-medium text-neutral-950 hover:border-amber-300 hover:bg-amber-300 hover:text-neutral-950 active:bg-amber-500" rel="nofollow" download><x-icon name="download" class="size-4" />Download replay</a>
                @else
                    <p class="text-sm {{ $muted }}">The replay file is not available to download just now.</p>
                @endif
            </div>
        </header>

        <div class="flex flex-col gap-4 xl:grid xl:grid-cols-2 xl:items-start">
            {{-- Stays in view beside a long tab, such as a build order or the units playing. --}}
            <div class="min-w-0 xl:sticky xl:top-4">
                <x-replays.map-card :card="$replay['map_card']" :title="$title" :heat="$heat" :base="$base" :href="$replay['map_slug'] === null ? null : '/map/'.$replay['map_slug']" />
            </div>

            <section aria-label="Match" class="flex min-w-0 flex-col gap-4">
                {{-- Coilbox's tabs, as links so each works without JavaScript and keeps its place in the address. They wrap onto a second line rather than scroll, so every tab stays in sight (#943). --}}
                <nav aria-label="Replay sections" class="w-fit max-w-full rounded-lg bg-neutral-900 p-1">
                    <ul class="flex flex-wrap gap-1 text-sm">
                        @foreach ($tabs as $key => $label)
                            <li><a href="{{ $tabHref($key) }}" @if ($tab === $key) aria-current="page" @endif class="block whitespace-nowrap rounded-md px-3 py-1.5 transition-colors {{ $tab === $key ? 'bg-neutral-700 text-white' : 'text-neutral-400 hover:text-neutral-100 active:text-neutral-100' }}">{{ $label }}</a></li>
                        @endforeach
                    </ul>
                </nav>

                @if ($tab === 'summary')
                    <div class="flex flex-col gap-5">
                        <ul class="grid grid-cols-[repeat(auto-fit,minmax(9rem,1fr))] gap-3" aria-label="Headline figures">
                            @foreach ($replay['tiles'] as $tile)
                                <li class="flex flex-col gap-1 rounded-lg border border-neutral-800 bg-card p-3 sm:p-4">
                                    <span class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide {{ $muted }}"><x-icon :name="$tile['icon']" class="size-3.5" />{{ $tile['label'] }}</span>
                                    @if ($tile['label'] === 'Result')
                                        <span class="hidden text-2xl font-semibold [body:has(#replays-show-results:checked)_&]:block">{{ $tile['value'] }}</span>
                                        <label for="replays-show-results" class="w-fit cursor-pointer text-sm text-neutral-300 underline underline-offset-4 hover:text-white [body:has(#replays-show-results:checked)_&]:hidden">Hidden. Show who won</label>
                                    @else
                                        <span class="text-2xl font-semibold tabular-nums">{{ $tile['value'] }}</span>
                                    @endif
                                    @if ($tile['sub'] !== null)
                                        <span class="text-xs {{ $muted }}">{{ $tile['sub'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>

                        <x-replays.roster :sides="$replay['sides']" :spectators="$replay['spectators']" />

                        @if ($figures !== null)
                            <x-replays.stats-grid :figures="$figures" :teams="$replay['builds']" :minutes="$minutes" :game-id="$replay['game_id']" :base="$base" />
                            <x-replays.side-bars :figures="$figures" :teams="$replay['builds']" :history="$replay['history']" :minutes="$minutes" :game-id="$replay['game_id']" />
                        @endif
                        @if ($scouting !== [])
                            <x-replays.scouting :sides="$scouting" :base="$base" :buildpics="$buildpics" :unit-names="$unitNames" />
                        @endif

                        @if ($replay['awards'] !== [])
                            {{-- Awards give the winner away, so they are hidden with the result. --}}
                            <p class="text-sm {{ $muted }} [body:has(#replays-show-results:checked)_&]:hidden">Awards are hidden with the result. <label for="replays-show-results" class="cursor-pointer text-neutral-300 underline underline-offset-4 hover:text-white">Show who won</label></p>
                            <section class="hidden flex-col gap-2 [body:has(#replays-show-results:checked)_&]:flex">
                                <h2 class="{{ $h2 }}">Awards</h2>
                                <dl class="{{ $card }} grid gap-3 p-3 text-sm sm:grid-cols-2">
                                    @foreach ($replay['awards'] as $award)
                                        <div class="flex flex-col gap-1">
                                            <dt class="text-xs {{ $muted }}">{{ $award['title'] }}</dt>
                                            @foreach ($award['places'] as $place)
                                                <dd class="flex flex-wrap items-baseline justify-between gap-x-3">
                                                    <span class="min-w-0 flex-[1_1_8rem] break-words"><span class="tabular-nums {{ $muted }}">{{ $place['place'] }}.</span> {{ $place['team'] }}</span>
                                                    @if ($place['value'] !== null)
                                                        <span class="shrink-0 tabular-nums {{ $muted }}">{{ $place['value'] }}</span>
                                                    @endif
                                                </dd>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </dl>
                                @if ($replay['awards_source'] === 'recorded')
                                    <p class="text-xs {{ $muted }}">As {{ $replay['game'] }} recorded them in the replay.</p>
                                @else
                                    <p class="text-xs {{ $muted }}">Worked out from the analysis below, as Coilbox works them out. Amounts are in metal.@if ($replay['awards_unpriced'] > 0) {{ $replay['awards_unpriced'] === 1 ? 'One enemy unit destroyed has no known cost and counts nothing.' : number_format($replay['awards_unpriced']).' enemy units destroyed have no known cost and count nothing.' }}@endif</p>
                                @endif
                            </section>
                        @endif

                        <section class="flex flex-col gap-2">
                            <h2 class="{{ $h2 }}">Details</h2>
                            <dl class="{{ $card }} grid grid-cols-[auto_minmax(0,1fr)] gap-x-6 gap-y-1.5 p-3 text-sm">
                                <dt class="{{ $muted }}">Game id</dt><dd class="break-all font-mono text-xs leading-5">{{ $replay['game_id'] }}</dd>
                                <dt class="{{ $muted }}">Map</dt><dd class="break-words">@if ($replay['map_slug'] !== null)<a href="/map/{{ $replay['map_slug'] }}" class="underline underline-offset-4 hover:text-white active:text-white">{{ $replay['map'] }}</a>@else{{ $replay['map'] }}@endif</dd>
                                <dt class="{{ $muted }}">Played</dt><dd>{{ Dates::format($replay['started_at'], true) }} UTC</dd>
                                <dt class="{{ $muted }}">File size</dt><dd>{{ number_format($replay['size'] / 1048576, 1) }} MB</dd>
                            </dl>
                        </section>
                        {{-- The analysis parts, after Details, where Coilbox's Summary tab has them. --}}
                        @if ($replay['analysis'] !== null)
                            <x-replays.analysis :analysis="$replay['analysis']" :value="$value" :base="$base" />
                        @endif
                    </div>
                @elseif ($tab === 'economy')
                    <div class="flex flex-col gap-5">
                        {{-- From the stats file, so a replay with a file and no history still has this tab. --}}
                        @if ($advantage !== null)
                            <x-replays.advantage :advantage="$advantage" :choice="$advantageChoice" :base="$base" :duration="intdiv(max(0, $figures->lastFrame() - $figures->firstFrame()), max(1, $figures->framesPerSecond()))" />
                        @elseif ($hasStats)
                            <p class="text-sm {{ $muted }}">This replay's match stats file could not be read.</p>
                        @endif
                        @if ($economy !== null && $economy->analysed())
                            <x-replays.economy-health :economy="$economy" :base="$base" :duration="intdiv(max(0, $figures->lastFrame() - $figures->firstFrame()), max(1, $figures->framesPerSecond()))" />
                        @endif
                        @if ($replay['history'] !== null)
                            <section class="flex flex-col gap-3">
                                <h2 class="{{ $h2 }}">Match statistics</h2>
                                <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs {{ $muted }}" aria-label="Teams">
                                    @foreach ($replay['history']['teams'] as $team)
                                        <li class="flex items-center gap-1.5"><span class="size-3 rounded-sm border border-neutral-700" style="background: {{ $team['colour'] ?? '#94a3b8' }}"></span>{{ $team['name'] }}</li>
                                    @endforeach
                                </ul>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    @foreach (ReplayPage::CHARTS as $column => $label)
                                        <x-replays.chart :label="$label" :column="$column" :history="$replay['history']" />
                                    @endforeach
                                </div>
                            </section>
                        @endif
                    </div>
                @elseif ($tab === 'builds')
                    <x-replays.build-orders :part="$wideBuilds ? 'top' : 'all'" :builds="$replay['builds']" :units="$replay['units']" :minutes="$minutes" :action="$base" :buildpics="$buildpics" :ready="$ready" :list="$list" :analysed="$replay['analysis'] !== null" />
                @elseif ($tab === 'armies')
                    @if ($armies !== null)
                        <x-replays.armies :figures="$figures" :armies="$armies" :teams="$replay['builds']" :minutes="$minutes" :game-id="$replay['game_id']" :base="$base" :buildpics="$buildpics" :unit-names="$unitNames" />
                    @else
                        <p class="text-sm {{ $muted }}">This replay's match stats file could not be read.</p>
                    @endif
                @elseif ($tab === 'battles')
                    @if ($battles !== null)
                        <x-replays.battles :battles="$battles" :figures="$figures" :base="$base" :buildpics="$buildpics" :unit-names="$unitNames" />
                    @else
                        <p class="text-sm {{ $muted }}">This replay's match stats file could not be read.</p>
                    @endif
                @elseif ($tab === 'units')
                    @if ($units !== null)
                        <x-replays.unit-stats part="top" :units="$units" :team="$unitTeam" :sort="$unitSort" :rows="$unitRows" :row="$unitRow" :matchups="$unitMatchups" :base="$base" :game="$replay['game_shortname']" :catalogued="$catalogued" :buildpics="$buildpics" :unit-names="$unitNames" />
                    @else
                        <p class="text-sm {{ $muted }}">This replay's match stats file could not be read.</p>
                    @endif
                @else
                    <x-replays.event-list :timeline="$replay['timeline']" :show="$show" :base="$base" :moderator="$moderator" :game-id="$replay['game_id']" />
                @endif
            </section>
        </div>

        {{-- The table has more columns than fit beside the map, so it runs below it across the page (#943). Outside the grid, so the map stops before it. --}}
        @if ($tab === 'units' && $units !== null)
            <x-replays.unit-stats part="table" :units="$units" :team="$unitTeam" :sort="$unitSort" :rows="$unitRows" :row="$unitRow" :matchups="$unitMatchups" :base="$base" :game="$replay['game_shortname']" :catalogued="$catalogued" :buildpics="$buildpics" :unit-names="$unitNames" />
        @endif
    </div>

    {{-- More than two teams do not fit beside the map, so their table runs below it across the whole window (#874). Outside the grid, so the map stops before it. --}}
    @if ($wideBuilds)
        <x-replays.build-orders part="axis" class="min-w-0 px-6" :builds="$replay['builds']" :units="$replay['units']" :minutes="$minutes" :action="$base" :buildpics="$buildpics" :ready="$ready" :list="$list" :analysed="$replay['analysis'] !== null" />
    @endif

    <div class="flex flex-col gap-4 {{ App\Support\Ui::PAGE_WIDE }}">
        <x-ui.report-form noun="replay" :path="'/replays/'.$replay['game_id']" :signed-in="$signedIn" :state="session('replayReport')">If you played in this match and want it taken down, say so.</x-ui.report-form>
        @if ($moderator)
            <x-replays.moderate :game-id="$replay['game_id']" :chat-count="count(array_filter($replay['timeline'], fn ($r) => $r['kind'] === 'Chat'))" />
        @endif
    </div>
    </div>
</main>
@endsection

@if ($replay['map_card']['track'] !== null)
    @push('scripts')
        @vite('resources/js/replays/units.ts')
        @if ($figures !== null && $tab === 'summary')
            @vite('resources/js/replays/stats-grid.ts')
            @vite('resources/js/replays/side-bars.ts')
        @endif
        @if ($armies !== null)
            @vite('resources/js/replays/armies.ts')
        @endif
        {{-- Battles on the map's scrubber and its area, and the Battles tab's links (#914). --}}
        @if (($replay['map_card']['track']['stats'] ?? null) !== null)
            @vite('resources/js/replays/battles.ts')
        @endif
    @endpush
@endif
