{{-- One card of a mixed list: a widget, a skin or an item. `list` is the page
     of cards, with the pictures and drawings its items use. --}}
@props(['card', 'list', 'filters', 'origin'])
@use('App\Domain\Skins\Skins')
@use('App\Domain\Widgets\Widgets')
@if (isset($card['widget']))
    <x-gallery.listing-card :listing="$card['widget']" :kind="Widgets::KIND" :filters="$filters" />
@elseif (isset($card['skin']))
    <x-gallery.listing-card :listing="$card['skin']" :kind="Skins::KIND" :filters="$filters" />
@else
    @php $item = $card['item']; @endphp
    <x-gallery.item-card :item="$item" :filters="$filters" :origin="$origin"
        :picture="$item['map_name'] ? ($list['pictures'][$item['map_name']] ?? null) : null"
        :shape="$list['shapes'][$item['id']] ?? null"
        :counts="$list['counts'][$item['id']] ?? null"
        :units="$list['units'][$item['id']] ?? null"
        :title="$list['titles'][$item['id']] ?? null" />
@endif
