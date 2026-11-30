{{-- The top of a page: an optional breadcrumb, the h1, a short lede and the
     page's main actions. The lede is the default slot, the actions a named
     `actions` slot, which sits beside the title on a wide screen and under it
     on a phone. --}}
@props(['title', 'crumbs' => null, 'actions' => null])
<header {{ $attributes->class('flex flex-col gap-3') }}>
    @if ($crumbs)
        <x-ui.breadcrumb :crumbs="$crumbs" />
    @endif
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="flex min-w-0 flex-col gap-2">
            <h1 class="{{ App\Support\Ui::H1 }}">{{ $title }}</h1>
            @if ($slot->isNotEmpty())
                <div class="max-w-prose text-neutral-400">{{ $slot }}</div>
            @endif
        </div>
        @if ($actions)
            <div class="flex shrink-0 flex-wrap items-center gap-3">{{ $actions }}</div>
        @endif
    </div>
</header>
