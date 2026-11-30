{{--
    Where the map's owner, an author's owner or a moderator says it can be
    downloaded, in the order to try. Nothing at all when there are none, and
    the mirror guesses below stand on their own. The first is also the main
    button at the top of the page, so these are all secondary.
--}}
@use('App\Support\Ui')
@props(['downloads', 'slug'])
@if ($downloads !== [])
    <section class="flex flex-col gap-3 border-t border-neutral-900 pt-6">
        <h2 class="text-xl font-semibold tracking-tight">Download</h2>
        <ul class="flex flex-wrap gap-3">
            @foreach ($downloads as $i => $download)
                @php $host = parse_url($download['value'], PHP_URL_HOST); @endphp
                <li><a href="/map/{{ $slug }}/download/{{ $i }}" rel="nofollow noreferrer" class="{{ Ui::button('ghost', 'base', 'inline-block break-words') }}">{{ $download['kind'] === 'github' ? 'Releases on GitHub' : 'Download '.$download['filename'].($host ? ' from '.$host : '') }}</a></li>
            @endforeach
        </ul>
    </section>
@endif
