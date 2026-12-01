@extends('layouts.app', [
    'title' => $title,
    'description' => $metaDescription,
    'ogType' => 'article',
])

@use('App\Domain\Assets\Cdn')
@use('App\Domain\Games\Download')
@use('App\Domain\Games\Js')
@use('App\Domain\Games\Labels')
@use('App\Domain\Games\Page')
@use('App\Domain\Games\RichText')
@use('App\Support\Ui')

@php
    // The card style the games listing uses, so the ways on from this page
    // read as the same kind of thing as the cards that led here.
    $cardClass = 'group flex h-full rounded-md border border-neutral-800 bg-card transition-colors hover:border-neutral-600 active:border-neutral-500';
    $control = Ui::button('ghost', 'md');
    $slot = 'size-12 shrink-0 rounded';
@endphp

@section('content')
@php
    $uploads = Page::byUpload($page['downloads']);
    $primaryShown = false;
    // The download panel sits beside the title on a wide screen, so the way to get the game is in view at once.
    $panel = $page['downloads'] !== [] || $page['links'] !== [] || $downloadCounts;
@endphp
<main id="main-content" tabindex="-1" class="relative flex-1">
    @if ($banner)
        <img src="{{ $banner }}" alt="" decoding="async" class="h-40 w-full object-cover sm:h-56"/>
        <x-games.backdrop.games-blank />
    @elseif ($bannerRenders !== [])
        {{-- The game's own units where a banner would be. Decorative, as a banner is. --}}
        <div aria-hidden="true" data-banner-renders class="flex h-40 items-end justify-center overflow-hidden border-b border-neutral-800 bg-[radial-gradient(ellipse_at_50%_100%,rgb(255_255_255/0.08),transparent_70%)] sm:h-56">
            @foreach ($bannerRenders as $i => $render)
                <img src="{{ $render['url'] }}" alt="" width="{{ $render['width'] }}" height="{{ $render['height'] }}" decoding="async" class="-mx-6 aspect-square h-[88%] w-auto shrink-0 object-contain {{ $i % 2 === 1 ? 'mb-[3%] brightness-75' : '-mb-[2%]' }}"/>
            @endforeach
        </div>
        <x-games.backdrop.games-blank />
    @else
        <x-games.backdrop.games />
    @endif
    <div class="relative z-10 flex flex-col gap-8 py-12 {{ Ui::PAGE_READING }}">
        <div class="flex flex-col gap-3">
            <x-games.breadcrumb :crumbs="[['label' => 'Games', 'href' => '/games'], ['label' => $title]]" />
            <div class="grid gap-6 {{ $panel ? 'lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start' : '' }}">
                <div class="flex min-w-0 flex-col gap-3">
                    <div class="flex items-center gap-4">
                        <x-games.logo :src="$logo" :alt="$title.' logo'" eager />
                        <h1 class="min-w-0 {{ Ui::H1 }}">{{ $title }}</h1>
                    </div>
                    @if ($describes)
                        <div class="flex flex-col gap-3">{!! RichText::paragraphsHtml($page['description'], 'max-w-prose text-neutral-300') !!}</div>
                    @endif
                    @if ($page['base_game'])
                        <p class="text-sm text-neutral-400" data-testid="base-game">Mutator of @if ($page['base'])<a class="{{ Ui::LINK }}" href="/games/{{ $page['base']['shortname'] }}">{{ $page['base']['title'] }}</a>@else<span class="text-neutral-300">{{ $page['base_game'] }}</span>@endif</p>
                    @endif
                    @if ($page['release'])
                        <p class="text-sm text-neutral-400">Game version {{ $page['release'] }}</p>
                    @endif
                </div>

                @if ($panel)
                    <aside class="flex flex-col gap-5 {{ Ui::CARD }}" aria-label="Get the game">
                        @if ($page['downloads'] !== [])
                            <div class="flex flex-col gap-3">
                                <h2 class="{{ Ui::SECTION_LABEL }}">Get the game</h2>
                                {{-- In the order to try them, the order coilbox walks them. The
                                     first link is the main action. A rapid tag is text, because
                                     there is nowhere for it to go. An address names its host, as
                                     on map pages. --}}
                                <ul class="flex flex-col gap-2">
                                    @foreach ($uploads['current'] as $i => $download)
                                        @php
                                            $href = Download::downloadHref($download);
                                            $host = parse_url($download['value'], PHP_URL_HOST);
                                        @endphp
                                        @if ($href === null)
                                            <li class="flex flex-col gap-1 text-sm text-neutral-400">Install with rapid <code class="w-fit select-all break-all rounded bg-neutral-900 px-2 py-1 font-mono text-neutral-200">{{ $download['value'] }}</code></li>
                                        @else
                                            <li><a href="/games/{{ $page['shortname'] }}/download/{{ $i }}" rel="nofollow noreferrer" class="{{ Ui::button($primaryShown ? 'ghost' : 'primary', 'base', 'block break-words text-center') }}">{{ match (true) { $download['kind'] === 'github' => 'Releases on GitHub', default => 'Download '.($download['filename'] ?? 'this game').($host ? ' from '.$host : '') } }}</a></li>
                                            @php $primaryShown = true; @endphp
                                        @endif
                                    @endforeach
                                </ul>
                                @if ($uploads['older'] !== [])
                                    <details class="text-sm text-neutral-400">
                                        <summary class="cursor-pointer py-1 text-neutral-300 hover:text-white">Older versions</summary>
                                        <ul class="mt-2 flex flex-col gap-2">
                                            @foreach ($uploads['older'] as $upload)
                                                <li class="flex flex-col gap-1">
                                                    <span class="text-neutral-200">{{ $upload['version'] !== '' ? 'Version '.$upload['version'] : $upload['filename'] }}</span>
                                                    @foreach ($upload['copies'] as $i => $copy)
                                                        <a href="/games/{{ $page['shortname'] }}/download/{{ $i }}" rel="nofollow noreferrer" class="break-all {{ Ui::LINK }}">{{ $copy['filename'] }} from {{ parse_url($copy['value'], PHP_URL_HOST) }}</a>
                                                    @endforeach
                                                </li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
                            </div>
                        @endif
                        @if ($downloadCounts)
                            <p class="text-sm text-neutral-400" data-testid="download-count"><span class="text-neutral-100">{{ number_format($downloadCounts['total']) }}</span> {{ $downloadCounts['total'] === 1 ? 'download' : 'downloads' }}, {{ number_format($downloadCounts['last30']) }} in the last 30 days</p>
                        @endif
                        {{-- They leave the hub, so each carries the outbound arrow. --}}
                        @if ($page['links'] !== [])
                            <div class="flex flex-col gap-3">
                                <h2 class="{{ Ui::SECTION_LABEL }}">Links</h2>
                                <ul class="flex flex-wrap gap-2">
                                    @foreach ($page['links'] as $gameLink)
                                        <li>
                                            <a href="{{ $gameLink['url'] }}" rel="noopener noreferrer" class="{{ Ui::button('ghost', 'md', 'flex items-center gap-2') }}">{{ $gameLink['label'] }}<x-icon name="external" class="w-3.5 text-neutral-400" /></a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </aside>
                @endif
            </div>
            @if ($ownerControls)
                {{-- The pen and the hide switch, for the owner or a moderator. --}}
                <div class="flex flex-wrap items-center gap-3 pt-1">
                    <a href="/games/{{ $page['shortname'] }}/edit" class="{{ $control }}">Edit this game</a>
                    <x-moderation.toggle-form :action="'/games/'.$page['shortname'].'/edit/visibility'" :fields="['shortname' => $page['shortname'], 'hidden' => 'true', 'onSuccess' => 'edit']" label="Hide this game" form-class="flex flex-col items-start gap-1.5" :button-class="$control" />
                </div>
            @endif
        </div>

        <section class="flex flex-col gap-3" aria-labelledby="game-factions">
            <h2 id="game-factions" class="{{ Ui::SECTION_LABEL }}">Factions</h2>
            @if ($page['factions'] !== [])
                <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($page['factions'] as $faction)
                        @php
                            $commander = $commanders[$faction['key']] ?? null;
                            $hasPicture = $faction['logo_path'] !== null || $commander !== null || $factionSlots;
                            $render = $commander !== null ? ($factionRenders[$commander['unit_name']] ?? null) : null;
                        @endphp
                        <li>
                            <a class="{{ $cardClass }} items-center gap-3 overflow-hidden {{ $hasPicture ? 'p-2 pr-4' : 'px-4 py-3' }}{{ $render ? ' min-h-20 pr-0' : '' }}" href="/games/{{ $page['shortname'] }}/units?faction={{ Js::encodeURIComponent($faction['key']) }}">
                                @if ($faction['logo_path'] !== null)
                                    <img src="{{ Cdn::staticTierUrl($faction['logo_path']) }}" alt="" width="48" height="48" loading="lazy" decoding="async" class="{{ $slot }} bg-black object-contain"/>
                                @elseif ($commander !== null)
                                    <x-games.commander-picture :commander="$commander" :class="$slot.' bg-black'" />
                                @elseif ($factionSlots)
                                    <span aria-hidden="true" class="{{ $slot }} flex items-center justify-center bg-neutral-900"><x-icon name="games" class="w-5 text-neutral-600" /></span>
                                @endif
                                <span class="flex min-w-0 flex-col">
                                    <span class="break-words font-medium text-neutral-100 transition-colors group-hover:text-white group-active:text-white">{{ $faction['name'] }}</span>
                                    @if ($faction['tagline'] ?? null)
                                        <span class="break-words text-sm text-neutral-400">{{ $faction['tagline'] }}</span>
                                    @endif
                                </span>
                                @if ($render)
                                    {{-- The side's start unit, so each side has a face. --}}
                                    <img src="{{ $render['url'] }}" alt="" width="{{ $render['width'] }}" height="{{ $render['height'] }}" loading="lazy" decoding="async" class="-my-4 ml-auto size-24 shrink-0 object-contain transition-transform duration-300 motion-safe:group-hover:scale-105"/>
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-neutral-400">Nobody has reported this game&rsquo;s sides yet.</p>
            @endif
        </section>

        <section class="flex flex-col gap-3" aria-labelledby="game-explore">
            <h2 id="game-explore" class="{{ Ui::SECTION_LABEL }}">Explore</h2>
            <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($onward as $way)
                    <li>
                        <a class="{{ $cardClass }} flex-col gap-1 p-4" href="{{ $way['href'] }}">
                            <span class="font-medium text-neutral-100 transition-colors group-hover:text-white group-active:text-white">{{ $way['name'] }}</span>
                            <span class="text-sm text-pretty text-neutral-400">{{ $way['detail'] }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>

        @if ($replayTotals)
            <x-games.replay-totals :totals="$replayTotals" :base="'/games/'.$page['shortname']" :game="$page['shortname']" :pictures="$unitPictures" />
        @endif

        @if ($page['mutators'] !== [])
            <section class="flex flex-col gap-3" aria-labelledby="game-mutators">
                <h2 id="game-mutators" class="{{ Ui::SECTION_LABEL }}">Mutators</h2>
                <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($page['mutators'] as $mutator)
                        <li>
                            <a class="{{ $cardClass }} items-center px-4 py-3" href="/games/{{ $mutator['shortname'] }}">
                                <span class="min-w-0 break-words font-medium text-neutral-100 transition-colors group-hover:text-white group-active:text-white">{{ $mutator['title'] }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($ownershipAsk)
            {{-- Claiming a game is rare, so the ask folds down to one quiet line. --}}
            <details>
                <summary class="w-fit cursor-pointer list-none text-sm text-neutral-400 underline-offset-4 transition-colors hover:text-neutral-200 hover:underline active:text-neutral-200 active:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-400">Are you this game&rsquo;s author?</summary>
                <form method="post" action="/games/{{ $page['shortname'] }}/ownership" class="mt-3 flex max-w-xl flex-col gap-2">
                    @csrf
                    <label for="ownership-note" class="text-sm uppercase tracking-wide text-neutral-400">Say who you are and how you&rsquo;re involved</label>
                    <textarea id="ownership-note" name="note" rows="4" maxlength="2000" class="w-full resize-none rounded-md border border-neutral-800 bg-card px-3 py-2 text-sm text-neutral-100 focus-visible:border-neutral-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-400"></textarea>
                    <button type="submit" class="self-start rounded-md bg-neutral-100 px-5 py-2.5 text-sm font-medium text-neutral-900 transition-colors hover:bg-white active:bg-neutral-300">Request ownership</button>
                </form>
            </details>
        @endif

        <p class="text-sm text-neutral-400"><a class="{{ Ui::LINK }}" href="/games">Every game the hub knows about</a>.</p>
    </div>
</main>
@endsection
