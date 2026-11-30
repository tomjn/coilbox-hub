{{--
    The filters above the replay list. The form is a GET to the same route, so
    it works with scripting off. The page is not in the form, because a filter
    change starts at page one.
--}}
@props(['filters', 'options'])
@use('App\Domain\Replays\ReplayList')
@use('App\Support\Ui')
@php
    $control = Ui::FIELD.' min-h-9';
    $label = 'text-sm uppercase tracking-wide text-neutral-400';
    $chevron = '<svg aria-hidden="true" viewBox="0 0 16 16" class="pointer-events-none absolute right-3 top-1/2 size-4 -translate-y-1/2 text-neutral-400"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.5"></path></svg>';
    $focus = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-400';
    $length = ReplayList::lengthChoice($filters);
    // A length a quick link set is shown by that link, so it does not open "More filters".
    $hidden = ['min_players', 'max_players', ...($length === null ? ['min_length', 'max_length'] : []), 'from', 'to', 'analysis', 'track'];
    $more = array_filter(array_intersect_key($filters, array_flip($hidden)), fn ($value) => $value !== null) !== [];
    $chip = 'inline-flex min-h-8 items-center gap-1.5 rounded-full border px-3 text-sm transition-colors '.$focus;
    $chipOff = 'border-neutral-800 text-neutral-300 hover:border-neutral-600 hover:text-neutral-100 active:border-neutral-500 active:text-neutral-100';
    $chipOn = 'border-neutral-200 bg-neutral-200 font-medium text-neutral-900';
    $hint = fn (?int $min, ?int $max) => match (true) {
        $min === null => 'under '.$max.' min',
        $max === null => $min.' min or more',
        default => $min.' to '.$max.' min',
    };
    $lengths = [['Any', null, null, null, $filters['min_length'] === null && $filters['max_length'] === null]];
    foreach (ReplayList::LENGTHS as $key => [$min, $max]) {
        $lengths[] = [ucfirst($key), $hint($min, $max), $min, $max, $length === $key];
    }
    $formats = ['Any' => null, '1v1' => '1v1', 'Teams' => 'teams', 'FFA' => 'ffa'];
    $box = 'size-4 accent-amber-500 '.$focus;
    // A linked game or map with no replay stays chosen, so the next search keeps it.
    $choices = fn (array $held, ?string $chosen) => $chosen === null || in_array($chosen, $held, true) ? $held : [$chosen, ...$held];
    $numbers = [
        'min_players' => ['Players, at least', 1],
        'max_players' => ['Players, at most', 1],
        'min_length' => ['Minutes, at least', 0],
        'max_length' => ['Minutes, at most', 0],
    ];
@endphp
<form class="group flex flex-wrap items-center gap-2" action="/replays" role="search" aria-label="Filter replays" data-busy-form>
    <input type="search" name="player" value="{{ $filters['player'] ?? '' }}" placeholder="Player name..." aria-label="Player name" aria-keyshortcuts="/" class="{{ $control }} min-w-0 sm:w-auto sm:flex-1" data-search-shortcut>

    @foreach ([['game', 'Game', 'Any game', $options['games']], ['map', 'Map', 'Any map', $options['maps']]] as [$name, $title, $any, $held])
        <div class="relative w-full sm:w-52">
            <select name="{{ $name }}" aria-label="{{ $title }}" class="{{ $control }} appearance-none pr-9">
                <option value="">{{ $any }}</option>
                @foreach ($choices($held, $filters[$name]) as $value)
                    <option value="{{ $value }}" @selected($filters[$name] === $value)>{{ $value }}</option>
                @endforeach
            </select>{!! $chevron !!}
        </div>
    @endforeach

    <button type="submit" class="{{ Ui::button() }} min-h-9">Apply</button>

    @if (ReplayList::isFiltered($filters))
        <a class="inline-flex min-h-9 items-center rounded-md px-2 text-sm text-neutral-400 hover:text-neutral-200 active:text-neutral-200 {{ $focus }}" href="/replays">Clear</a>
    @endif

    <details{{ $more ? ' open' : '' }} class="open:w-full">
        <summary class="inline-flex min-h-9 cursor-pointer items-center rounded-md px-2 text-sm text-neutral-300 hover:text-neutral-100 active:text-neutral-100 {{ $focus }}">More filters</summary>
        <div class="mt-2 grid grid-cols-2 gap-4 border-b border-neutral-900 pb-4 lg:grid-cols-4">
            @foreach ($numbers as $name => [$title, $lowest])
                <div class="flex min-w-0 flex-col gap-1.5">
                    <label for="replays-{{ $name }}" class="{{ $label }}">{{ $title }}</label>
                    <input id="replays-{{ $name }}" type="number" min="{{ $lowest }}" class="{{ $control }}" name="{{ $name }}" value="{{ $filters[$name] ?? '' }}">
                </div>
            @endforeach
            @foreach (['from' => 'Played from', 'to' => 'Played until'] as $name => $title)
                <div class="flex min-w-0 flex-col gap-1.5">
                    <label for="replays-{{ $name }}" class="{{ $label }}">{{ $title }}</label>
                    <input id="replays-{{ $name }}" type="date" class="{{ $control }} [color-scheme:dark]" name="{{ $name }}" value="{{ $filters[$name] ?? '' }}">
                </div>
            @endforeach
            @foreach (['analysis' => ['Analysis', 'an analysis'], 'track' => ['Track', 'a track']] as $name => [$title, $thing])
                <div class="flex min-w-0 flex-col gap-1.5">
                    <label for="replays-{{ $name }}" class="{{ $label }}">{{ $title }}</label>
                    <div class="relative">
                        <select id="replays-{{ $name }}" name="{{ $name }}" class="{{ $control }} appearance-none pr-9">
                            <option value="">With or without</option>
                            <option value="yes" @selected($filters[$name] === 'yes')>With {{ $thing }}</option>
                            <option value="no" @selected($filters[$name] === 'no')>Without {{ $thing }}</option>
                        </select>{!! $chevron !!}
                    </div>
                </div>
            @endforeach
        </div>
    </details>

    <div class="flex w-full flex-wrap items-center gap-x-6 gap-y-3">
        <div role="group" aria-labelledby="replays-quick-length" class="flex flex-wrap items-center gap-1.5">
            <span id="replays-quick-length" class="mr-1 text-xs uppercase tracking-wide text-neutral-400">Length</span>
            @foreach ($lengths as [$title, $range, $min, $max, $on])
                <a{!! $on ? ' aria-current="true"' : '' !!} class="{{ $chip }} {{ $on ? $chipOn : $chipOff }}" href="{{ ReplayList::href($filters, ['min_length' => $min, 'max_length' => $max]) }}">{{ $title }}@if ($range !== null)<span class="text-xs opacity-70">{{ $range }}</span>@endif</a>
            @endforeach
        </div>
        <div role="group" aria-labelledby="replays-quick-format" class="flex flex-wrap items-center gap-1.5">
            <span id="replays-quick-format" class="mr-1 text-xs uppercase tracking-wide text-neutral-400">Format</span>
            @foreach ($formats as $title => $format)
                <a{!! $filters['format'] === $format ? ' aria-current="true"' : '' !!} class="{{ $chip }} {{ $filters['format'] === $format ? $chipOn : $chipOff }}" href="{{ ReplayList::href($filters, ['format' => $format]) }}">{{ $title }}</a>
            @endforeach
        </div>
        <label class="inline-flex min-h-8 cursor-pointer items-center gap-2 text-sm text-neutral-300">
            <input type="checkbox" class="{{ $box }}" name="bots" value="no" {{ $filters['bots'] === 'no' ? 'checked ' : '' }}data-submit-on-change>
            Hide games with bots
        </label>
        {{-- Not a filter, so it has no name: ticking it changes no link and keeps the page. --}}
        <label class="inline-flex min-h-8 cursor-pointer items-center gap-2 text-sm text-neutral-300 sm:ml-auto">
            <input type="checkbox" id="replays-show-results" class="{{ $box }}">
            Show results
        </label>
        <script>
            (() => {
                // Remembers the choice for the next page and visit. Storage may be turned off, and then it is not remembered.
                const box = document.getElementById('replays-show-results');
                try {
                    box.checked = localStorage.getItem('replays.show-results') === '1';
                    box.addEventListener('change', () => localStorage.setItem('replays.show-results', box.checked ? '1' : '0'));
                } catch {}
            })();
        </script>
    </div>
</form>
