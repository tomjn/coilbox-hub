{{--
    Where to look for a map's archive. components/MapMirrors.tsx.

    Nothing at all when there are no links. "Look for it on", never "download":
    nothing has asked the host whether it holds this map.
--}}
@props(['links'])
@use('App\Support\Ui')
@if ($links !== [])
    <section class="flex flex-col gap-3 border-t border-neutral-900 pt-6">
        <h2 class="text-xl font-semibold tracking-tight">Where to look for this map</h2>
        <p class="text-sm text-neutral-400">These sites host map archives and may have this one. The hub has not checked.</p>
        <ul class="flex flex-wrap gap-3">
            @foreach ($links as $link)
                <li><a href="{{ $link['url'] }}" target="_blank" rel="nofollow noreferrer" class="{{ Ui::button('ghost', 'base', 'inline-block') }}">Look for it on {{ $link['name'] }}<span class="sr-only"> (opens in a new tab)</span></a></li>
            @endforeach
        </ul>
    </section>
@endif
