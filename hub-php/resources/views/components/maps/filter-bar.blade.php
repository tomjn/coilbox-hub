{{--
    The filter bar above the map listing: quick chips, a search box, the sort
    order and a "More filters" panel for the rest. Laid out like the map page
    in the Coilbox app.

    The chips are links, so they work with scripting off. The form is a GET to
    the same route and keeps the chips by sending them as hidden fields. The
    page is not in the form, because a filter change starts at page one.
--}}
@props(['filters'])
@use('App\Domain\Maps\Listing')
@use('App\Domain\Replays\MapTotals')
@use('App\Support\Ui')
@php
    $control = Ui::FIELD;
    $label = 'text-sm font-medium text-neutral-200';
    $chevron = '<svg aria-hidden="true" viewBox="0 0 16 16" class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-neutral-400"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.5"></path></svg>';
    $chipOff = 'border-neutral-800 text-neutral-300 hover:border-neutral-600 active:border-neutral-500 hover:text-neutral-100 active:text-neutral-100';
    $chipOn = 'border-amber-500 text-amber-400';
    $sizeLabels = ['small' => 'Small, up to 12 squares', 'medium' => 'Medium, up to 20 squares', 'large' => 'Large, over 20 squares'];
    $sortLabels = ['name' => 'Name', 'size' => 'Longer edge largest first', 'players' => 'Players most first', 'added' => 'Recently added', 'uploaded' => 'Upload date', 'popular-month' => 'Popular this month', 'popular-6-months' => 'Popular, last 6 months', 'played-month' => 'Most matches this month', 'played-6-months' => 'Most matches, last 6 months'];
    $playedLabels = ['1v1' => '1v1', 'small' => 'Small teams, up to 5 a side', 'large' => 'Large teams, 6 or more a side', 'ffa' => 'Free for all'];
    $chipTags = ['water map', 'tidal', 'windy'];
    $keptTags = array_values(array_intersect($filters['tag'], $chipTags));
    $freeTags = array_values(array_diff($filters['tag'], $chipTags));
    $freeTag = $freeTags[0] ?? null;
    $more = $filters['author'] !== null || $filters['size'] !== null || $filters['players'] !== null || $filters['played'] !== null || $freeTag !== null;
@endphp
<div class="flex flex-wrap items-baseline gap-2">
    @foreach (Listing::chips($filters) as $chip)
        <a href="{{ $chip['href'] }}" @if ($chip['active']) aria-current="true" @endif class="inline-flex min-h-9 items-center rounded-md border bg-card px-3 text-sm font-medium transition-colors {{ $chip['active'] ? $chipOn : $chipOff }}">{{ $chip['label'] }}</a>
    @endforeach

    {{-- A GET to this same route, so it works with scripting off. --}}
    <form class="group flex w-full min-w-0 flex-wrap items-center gap-2 sm:w-auto sm:min-w-auto sm:flex-auto" action="/maps" data-busy-form>
        @foreach ($filters['play'] as $type)
            <input type="hidden" name="play" value="{{ $type }}">
        @endforeach
        @foreach ($keptTags as $tag)
            <input type="hidden" name="tag" value="{{ $tag }}">
        @endforeach
        {{-- The Tag box holds the first of these, so the rest ride along and a search does not drop them. --}}
        @foreach (array_slice($freeTags, 1) as $tag)
            <input type="hidden" name="tag" value="{{ $tag }}">
        @endforeach
        @if ($filters['featured'])
            <input type="hidden" name="featured" value="1">
        @endif

        <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search maps..." aria-label="Search maps" aria-keyshortcuts="/" class="{{ $control }} min-h-9 w-full min-w-0 sm:w-auto sm:min-w-48 sm:max-w-sm sm:flex-1" data-search-shortcut>

        <label for="maps-sort" class="text-sm text-neutral-400">Sort by</label>
        <div class="relative">
            <select id="maps-sort" name="sort" class="{{ $control }} min-h-9 w-auto appearance-none pr-9" data-submit-on-change>
                @foreach (Listing::SORTS as $sort)
                    <option value="{{ $sort }}" @selected($filters['sort'] === $sort)>{{ $sortLabels[$sort] }}</option>
                @endforeach
            </select>{!! $chevron !!}
        </div>
        {{-- Without scripting a new sort order needs a button, and the one in More filters may be closed. --}}
        <noscript><button type="submit" class="{{ Ui::button() }}">Apply</button></noscript>

        @if (Listing::isFiltered($filters))
            <a class="inline-flex min-h-9 items-center rounded-md px-2 text-sm {{ Ui::LINK }}" href="/maps">Clear</a>
        @endif

        <details{{ $more ? ' open' : '' }} class="group/more open:w-full">
            {{-- A bordered button with a chevron that turns, so it reads as something that opens. --}}
            <summary class="{{ Ui::button('ghost', 'md', 'inline-flex min-h-9 cursor-pointer list-none items-center gap-1.5 [&::-webkit-details-marker]:hidden') }}">More filters<svg aria-hidden="true" viewBox="0 0 16 16" class="size-4 text-neutral-400 transition-transform group-open/more:rotate-180"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.5"></path></svg></summary>
            {{-- Contained so the open panel does not push the form below the chips. --}}
            <div class="mt-2 grid gap-4 [contain:inline-size] border-b border-neutral-900 pb-4 sm:grid-cols-2 lg:grid-cols-4">
                <div class="flex flex-col gap-1.5">
                    <label for="maps-author" class="{{ $label }}">Made by</label>
                    <input id="maps-author" type="text" class="{{ $control }} min-h-9" name="author" value="{{ $filters['author'] ?? '' }}">
                </div>
                {{-- A text box rather than a list: the chips on the cards are how a reader finds a tag. --}}
                <div class="flex flex-col gap-1.5">
                    <label for="maps-tag" class="{{ $label }}">Tag</label>
                    <input id="maps-tag" type="text" class="{{ $control }} min-h-9" name="tag" value="{{ $freeTag ?? '' }}">
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="maps-size" class="{{ $label }}">Size</label>
                    <div class="relative">
                        <select id="maps-size" name="size" class="{{ $control }} min-h-9 appearance-none pr-9">
                            <option value="" @selected($filters['size'] === null)>Any size</option>
                            @foreach (Listing::SIZES as $size)
                                <option value="{{ $size }}" @selected($filters['size'] === $size)>{{ $sizeLabels[$size] }}</option>
                            @endforeach
                        </select>{!! $chevron !!}
                    </div>
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="maps-players" class="{{ $label }}">Players, at least</label>
                    <input id="maps-players" type="number" min="1" class="{{ $control }} min-h-9" name="players" value="{{ $filters['players'] ?? '' }}">
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="maps-played" class="{{ $label }}">Most played team size</label>
                    <div class="relative">
                        <select id="maps-played" name="played" aria-describedby="maps-played-hint" class="{{ $control }} min-h-9 appearance-none pr-9">
                            <option value="" @selected($filters['played'] === null)>Any team size</option>
                            @foreach (MapTotals::BANDS as $band)
                                <option value="{{ $band }}" @selected($filters['played'] === $band)>{{ $playedLabels[$band] }}</option>
                            @endforeach
                        </select>{!! $chevron !!}
                    </div>
                    <p id="maps-played-hint" class="text-sm text-neutral-400">From shared replays</p>
                </div>
                <div class="flex items-end">
                    <button type="submit" class="{{ Ui::button('ghost', 'base', 'min-h-9') }}">Apply filters</button>
                </div>
            </div>
        </details>
    </form>
</div>
