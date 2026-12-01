@props(['current'])
{{-- components/ModerationNav.tsx. One bar on every moderation page, full width
     under the site header so it never moves between pages of different
     widths. The current section is a tab and aria-current, not just a colour.
     Each state sets its own border colour, because two on one element resolve
     by stylesheet order. A queue with something waiting shows how many, so a
     moderator can see where the work is from any page. On a phone the bar is
     one row that scrolls sideways rather than three rows of links. --}}
@php
    $sections = \App\Http\Controllers\Moderation\ModerationController::SECTIONS;
    $client = \App\Auth\HubSession::client();
    $waiting = $client === null ? [] : \App\Domain\Moderation\Waiting::counts($client);
    $link = '-mb-px flex items-center gap-1.5 whitespace-nowrap border-b-2 px-2 py-2 text-sm transition-colors';
@endphp
<nav aria-label="Moderation" class="relative z-10 overflow-x-auto border-b border-neutral-900 px-6 pb-px">
    <ul class="-mx-2 flex items-center">
        @foreach ($sections as $id => $section)
            <li class="shrink-0">
                <a href="{{ $section['href'] }}" @if ($id === $current) aria-current="page" @endif class="{{ $link }} {{ $id === $current ? 'border-neutral-500 text-neutral-100' : 'border-transparent text-neutral-400 hover:text-neutral-300 active:text-neutral-300' }}">{{ $section['label'] }}@if (($waiting[$id] ?? 0) > 0)<span class="rounded-full bg-amber-400/15 px-1.5 text-xs font-medium tabular-nums text-amber-300">{{ $waiting[$id] }}<span class="sr-only"> waiting</span></span>@endif</a>
            </li>
        @endforeach
    </ul>
</nav>
