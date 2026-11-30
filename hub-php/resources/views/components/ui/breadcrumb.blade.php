{{-- The trail above a page's title. `crumbs` is a list of ['label', 'href'?].
     The last crumb is the current page and is never a link. A crumb whose
     href leaves the hub is not a link either. Long names are clipped, with
     the full name in the title. --}}
@props(['crumbs'])
<nav {{ $attributes->class('text-sm text-neutral-400') }} aria-label="Breadcrumb">
    <ol class="flex flex-wrap items-center gap-x-1.5">
        @foreach ($crumbs as $index => $crumb)
            @php $last = $index === count($crumbs) - 1; @endphp
            <li class="flex min-w-0 items-center gap-x-1.5">
                @if ($index > 0)<span aria-hidden="true" class="text-neutral-600">/</span>@endif
                @if (isset($crumb['href']) && ! $last && App\Support\Site::isOwnLink($crumb['href']))
                    <a title="{{ $crumb['label'] }}" class="inline-block max-w-xs truncate align-bottom underline-offset-4 transition-colors hover:text-white hover:underline active:underline" href="{{ $crumb['href'] }}">{{ $crumb['label'] }}</a>
                @else
                    <span title="{{ $crumb['label'] }}" @if ($last) aria-current="page" @endif class="inline-block max-w-xs truncate align-bottom text-neutral-300">{{ $crumb['label'] }}</span>
                @endif
            </li>
        @endforeach
    </ol>
</nav>
