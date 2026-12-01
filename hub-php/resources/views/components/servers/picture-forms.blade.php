{{--
    The icon and banner upload forms for a lobby server, on the moderators'
    form (#808) and the owner's (#809). `$path` is the form's address, which
    takes `/image` and `/image/remove` posts.
--}}
@use('App\Domain\Replays\LobbyServerPages')
@use('App\Support\Ui')
@props(['server', 'path', 'maxImageKb', 'section'])
@foreach ([
    ['logo', 'icon', 'Icon', 'Shown small beside the name. Square works best. PNG or WebP, up to '.$maxImageKb.' KB. A larger picture or a JPEG is shrunk or converted before it is sent.', 'size-16 object-contain'],
    ['banner', 'banner', 'Banner', 'Shown across the top of the page, cropped to fit. PNG or WebP, up to '.$maxImageKb.' KB. A larger picture or a JPEG is shrunk or converted before it is sent.', 'h-32 w-full object-cover'],
] as [$kind, $column, $name, $help, $shape])
    @php($url = LobbyServerPages::pictureUrl($server, $column))
    <section class="{{ $section }}" aria-labelledby="server-{{ $column }}">
        <h2 id="server-{{ $column }}" class="{{ Ui::SECTION_LABEL }}">{{ $name }}</h2>
        <p class="text-sm text-neutral-400">{{ $help }}</p>
        @if ($url !== null)
            <img src="{{ $url }}" alt="The current {{ strtolower($name) }}" class="rounded-md border border-neutral-800 bg-black {{ $shape }}">
        @endif
        {{-- The game picture script shrinks or converts the file and writes what it did into `note`. --}}
        <form method="post" action="{{ $path }}/image" enctype="multipart/form-data" class="flex flex-col gap-3" data-game-image>
            @csrf
            <input type="hidden" name="kind" value="{{ $kind }}">
            <input type="hidden" name="note" value="">
            <label for="server-{{ $column }}-file" class="text-sm text-neutral-400">{{ $name }} file</label>
            <input id="server-{{ $column }}-file" type="file" name="image" accept="image/png,image/webp,image/jpeg" required class="{{ Ui::FILE }}">
            <p role="alert" class="hidden text-sm text-red-400" data-refusal></p>
            <div class="flex flex-wrap items-center gap-3">
                @php($action = ($url === null ? 'Upload ' : 'Replace ').strtolower($name))
                <button type="submit" class="{{ Ui::button() }}" data-label="{{ $action }}">{{ $action }}</button>
            </div>
        </form>
        @if ($url !== null)
            <form method="post" action="{{ $path }}/image/remove">
                @csrf
                <input type="hidden" name="kind" value="{{ $kind }}">
                <button type="submit" class="{{ Ui::button('quiet') }}">Remove {{ strtolower($name) }}</button>
            </form>
        @endif
    </section>
@endforeach
