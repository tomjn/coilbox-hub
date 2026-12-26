{{-- The page links under a list of replay cards, players or maps. `href` gives a page number's address, and `noun` names what `count` counts. --}}
@props(['page', 'last', 'count', 'href', 'noun' => 'replay'])
@use('App\Domain\Gallery\GalleryQuery')
@php
    $step = 'flex min-h-9 min-w-9 items-center justify-center rounded-md border border-neutral-800 px-2 transition-colors hover:border-neutral-600 active:border-neutral-500 hover:text-neutral-200 active:text-neutral-200';
@endphp
<nav aria-label="Pages" class="flex flex-col items-center gap-3 text-sm text-neutral-400">
    <ul class="flex flex-wrap items-center justify-center gap-1.5">
        @if ($page > 1)
            <li><a class="{{ $step }}" href="{{ $href($page - 1) }}">Previous</a></li>
        @endif
        @foreach (GalleryQuery::pageNumbers($page, $last) as $number)
            @if ($number === GalleryQuery::PAGE_GAP)
                {{-- Not a control, so not in the tab order and not read out. --}}
                <li aria-hidden="true" class="px-1">&hellip;</li>
            @elseif ($number === $page)
                <li><span aria-current="page" class="{{ $step }} border-neutral-600 bg-neutral-900 text-neutral-100">{{ $number }}</span></li>
            @else
                <li><a class="{{ $step }}" href="{{ $href($number) }}">{{ $number }}</a></li>
            @endif
        @endforeach
        @if ($page < $last)
            <li><a class="{{ $step }}" href="{{ $href($page + 1) }}">Next</a></li>
        @endif
    </ul>
    <p>Page {{ $page }} of {{ $last }}, {{ $count === 1 ? '1 '.$noun : $count.' '.$noun.'s' }}</p>
</nav>
