{{-- The trail above a page's title. `crumbs` is a list of ['label', 'href'?].
     The last crumb is the current page and is never a link. A crumb whose
     href leaves the hub is not a link either. Long names are clipped, with
     the full name in the title. Each separator ends the crumb before it, so a
     wrapped line starts with a name. On a phone the current page is left
     out, with its separator, because the page title right below repeats it. --}}
@props(['crumbs'])
@php $count = count($crumbs); @endphp
<nav {{ $attributes->class('text-sm text-neutral-400') }} aria-label="Breadcrumb">
    <ol class="flex flex-wrap items-center gap-x-1.5">
        @foreach ($crumbs as $index => $crumb)
            @php
                $last = $index === $count - 1;
                $beforeLast = $index === $count - 2;
            @endphp
            <li class="flex min-w-0 items-center gap-x-1.5 {{ $last && $count > 1 ? 'max-sm:hidden' : '' }}">
                @if (isset($crumb['href']) && ! $last && App\Support\Site::isOwnLink($crumb['href']))
                    <a title="{{ $crumb['label'] }}" class="inline-block max-w-xs truncate align-bottom underline-offset-4 transition-colors hover:text-white hover:underline active:underline" href="{{ $crumb['href'] }}">{{ $crumb['label'] }}</a>
                @else
                    <span title="{{ $crumb['label'] }}" @if ($last) aria-current="page" @endif class="inline-block max-w-xs truncate align-bottom text-neutral-300">{{ $crumb['label'] }}</span>
                @endif
                @if (! $last)<span aria-hidden="true" class="text-neutral-600 {{ $beforeLast ? 'max-sm:hidden' : '' }}">/</span>@endif
            </li>
        @endforeach
    </ol>
</nav>
