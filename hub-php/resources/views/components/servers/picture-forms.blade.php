{{--
    The icon and banner upload forms for a lobby server, on the moderators'
    form (#808) and the owner's (#809). `$path` is the form's address, which
    takes `/image` and `/image/remove` posts.
--}}
@use('App\Domain\Replays\LobbyServerPages')
@props(['server', 'path', 'maxImageKb'])
@foreach ([
    ['logo', 'icon', 'Icon', 'Shown small beside the name. Square works best.', 'size-16 object-contain'],
    ['banner', 'banner', 'Banner', 'Shown across the top of the page, cropped to fit.', 'h-32 w-full object-cover'],
] as [$kind, $column, $name, $help, $shape])
    <x-ui.picture-form id="server-{{ $column }}" :name="$name" :path="$path" :url="LobbyServerPages::pictureUrl($server, $column)" :max-image-kb="$maxImageKb" :kind="$kind" :shape="$shape">{{ $help }}</x-ui.picture-form>
@endforeach
