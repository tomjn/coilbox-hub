@extends('layouts.app')

{{-- The page documents the desktop API, so the example bodies come from the controller. --}}
@section('content')
<main id="main-content" tabindex="-1" class="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-10 px-6 py-12">
    <header class="flex flex-col gap-3">
        <h1 class="text-3xl font-semibold tracking-tight">API</h1>
        <p class="text-neutral-300">
            Coilbox Hub has a read API. Use it to list the gallery, fetch one item, and read the
            games, map packs and lobby servers the hub holds. Every endpoint below answers a plain
            <x-developers.inline>GET</x-developers.inline>, needs no account and no key, and returns JSON unless the heading
            says otherwise. The sign in endpoints, the account's name and claiming a player page are the exceptions: their
            headings give the method, and they say when they need an access token.
        </p>
        <p class="text-neutral-300">
            The examples use <x-developers.inline>{{ $origin }}</x-developers.inline> as the host. Replace it with the hub you are
            calling.
        </p>
    </header>

    <nav aria-labelledby="endpoints-heading" class="flex flex-col gap-3">
        <h2 id="endpoints-heading" class="text-sm uppercase tracking-wide text-neutral-400">
            Endpoints
        </h2>
        <ul class="flex flex-col gap-2 text-sm">
            @foreach ($endpoints as $endpoint)
            <li>
                <a href="#{{ $endpoint['id'] }}" class="text-neutral-300 underline underline-offset-2 transition-colors hover:text-white">{{ $endpoint['label'] }}</a>
                <span class="break-all font-mono text-neutral-400">{{ $endpoint['path'] }}</span>
            </li>
            @endforeach
        </ul>
        <p class="text-sm text-neutral-400">
            Also on this page: <a class="underline underline-offset-2" href="#paging">paging</a>,
            <a class="underline underline-offset-2" href="#errors">errors</a>,
            <a class="underline underline-offset-2" href="#caching">caching and limits</a>,
            and <a class="underline underline-offset-2" href="#private">private endpoints</a>.
        </p>
    </nav>

    <x-developers.section id="items" title="List items" path="GET /api/v1/items">
        <p class="text-neutral-300">
            Returns one page of gallery items, newest first, optionally filtered. This is the
            endpoint behind the search and filters on the gallery page.
        </p>
        <x-developers.code label="Example request">curl "{{ $origin }}/api/v1/items?kind=preset&amp;sort=title"</x-developers.code>
        <x-developers.sub>Query parameters</x-developers.sub>
        <p class="text-neutral-300">
            Every parameter is optional. A parameter the endpoint does not know, or a single value
            parameter sent twice, is a 400 rather than being ignored, so a mistyped filter never
            returns an unfiltered list.
        </p>
        <x-developers.fields>
            @foreach ($itemsParams as $param)
            <x-developers.field :name="$param['name']" :type="$param['type']">{{ $param['text'] }}</x-developers.field>
            @endforeach
        </x-developers.fields>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-items</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="page" type="number">The page this response holds.</x-developers.field>
            <x-developers.field name="page_size" type="number">How many items fit on a page.</x-developers.field>
            <x-developers.field name="total" type="number">How many items match the filters, across all pages.</x-developers.field>
            <x-developers.field name="items" type="array">The items on this page. Each is described under <a class="underline underline-offset-2" href="#item-fields">item fields</a>.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <x-developers.code label="Example response">{{ $itemsExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['items']" />
    </x-developers.section>

    <x-developers.section id="item" title="Get one item" path="GET /api/v1/items/[id]">
        <p class="text-neutral-300">
            Returns one item by its id. Take the id from the <x-developers.inline>id</x-developers.inline> field of a list
            response. The response has the same fields as a list entry, plus
            <x-developers.inline>container_url</x-developers.inline>.
        </p>
        <x-developers.code label="Example request">curl {{ $origin }}/api/v1/items/{{ $firstId }}</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-item</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="item" type="object">The item.</x-developers.field>
        </x-developers.fields>
        <h3 id="item-fields" class="scroll-mt-6 text-sm uppercase tracking-wide text-neutral-400">
            Item fields
        </h3>
        <x-developers.fields>
            <x-developers.field name="id" type="string">The item's id, a UUID.</x-developers.field>
            <x-developers.field name="kind" type="string">One of {{ $kinds }}. The gallery calls a <x-developers.inline>module</x-developers.inline> a compound part.</x-developers.field>
            <x-developers.field name="mode" type="string or null">Only challenges have one, for example <x-developers.inline>warpath</x-developers.inline> or <x-developers.inline>conquest</x-developers.inline>. Null for every other kind.</x-developers.field>
            <x-developers.field name="title" type="string">The item's title.</x-developers.field>
            <x-developers.field name="description" type="string">The author's description. Can be empty.</x-developers.field>
            <x-developers.field name="game_name" type="string or null">The game, as a person reads it: the exact pinned build when the item names one, otherwise the shortname.</x-developers.field>
            <x-developers.field name="game_key" type="string or null">The game's shortname, which is what the game filter matches. Null when the item names its game only by an exact archive name.</x-developers.field>
            <x-developers.field name="map_name" type="string or null">The map the item uses, if any.</x-developers.field>
            <x-developers.field name="tags" type="array of strings">The item's tags.</x-developers.field>
            <x-developers.field name="author_name" type="string">The author's display name.</x-developers.field>
            <x-developers.field name="author_id" type="string or null">The author's account id, a UUID. Pass it as <x-developers.inline>account</x-developers.inline> to list that account's items. Unlike <x-developers.inline>author_name</x-developers.inline>, it does not change when the account is renamed.</x-developers.field>
            <x-developers.field name="created_at" type="string">When the item was published, as a timestamp with a UTC offset.</x-developers.field>
            <x-developers.field name="featured_at" type="string or null">When a moderator featured the item, or null. Featured items are listed first.</x-developers.field>
            <x-developers.field name="container_url" type="string">Only on this endpoint. The address of the item's container, which is the <a class="underline underline-offset-2" href="#container">next endpoint</a>.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <x-developers.code label="Example response">{{ $itemExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['item']" />
    </x-developers.section>

    <x-developers.section id="games" title="List games" path="GET /api/v1/games">
        <p class="text-neutral-300">
            Returns every game the hub holds, featured games first and then alphabetical. It takes
            no parameters and is not paged.
        </p>
        <x-developers.code label="Example request">curl {{ $origin }}/api/v1/games</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-games</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="games" type="array">The games. Each has the fields below.</x-developers.field>
            <x-developers.field name="games[].shortname" type="string">The game's identifier, used by the game filter of the items endpoint.</x-developers.field>
            <x-developers.field name="games[].title" type="string">The display name, or the shortname when the game has none.</x-developers.field>
            <x-developers.field name="games[].description" type="string or null">A short description.</x-developers.field>
            <x-developers.field name="games[].featured" type="boolean">Whether a moderator has featured the game.</x-developers.field>
            <x-developers.field name="games[].downloads" type="array">Where to get the game, best source first, empty when the hub knows none. Each entry has <x-developers.inline>kind</x-developers.inline> (one of {{ $downloadKinds }}) and <x-developers.inline>value</x-developers.inline> (a string). A <x-developers.inline>github</x-developers.inline> entry can have <x-developers.inline>asset</x-developers.inline>, part of the release archive's filename. A <x-developers.inline>url</x-developers.inline> entry can have <x-developers.inline>filename</x-developers.inline>, the name to save the file as. The hub gives the value as stored and does not resolve it to an address.</x-developers.field>
            <x-developers.field name="games[].logo" type="string or null">The address of the logo picture. It can be a path starting with <x-developers.inline>/assets/</x-developers.inline>, which you resolve against the host you called.</x-developers.field>
            <x-developers.field name="games[].card" type="string or null">The address of the card picture, in the same form as the logo.</x-developers.field>
            <x-developers.field name="games[].banner" type="string or null">The address of the banner the game's page draws as its header, in the same form as the logo.</x-developers.field>
            <x-developers.field name="games[].faction_count" type="number">How many factions the hub holds for the game.</x-developers.field>
            <x-developers.field name="games[].unit_count" type="number">How many units the hub holds for the game.</x-developers.field>
            <x-developers.field name="games[].item_count" type="number">How many gallery items name the game.</x-developers.field>
            <x-developers.field name="games[].base_game" type="string or null">The shortname of the game this one is built on, when it is a mutator. Null for any other game. The hub may not hold a game with that shortname yet.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <x-developers.code label="Example response">{{ $gamesExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['games']" />
    </x-developers.section>

    <x-developers.section id="map-packs" title="List map packs" path="GET /api/v1/map-packs">
        <p class="text-neutral-300">
            Returns the map packs moderators have put together, featured packs first. It takes no
            parameters and is not paged. A pack with no maps is left out. A pack that is not
            featured is listed with <x-developers.inline>featured</x-developers.inline> set to false.
        </p>
        <x-developers.code label="Example request">curl {{ $origin }}/api/v1/map-packs</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-map-packs</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="packs" type="array">The packs. Each has the fields below.</x-developers.field>
            <x-developers.field name="packs[].id" type="string">The pack's id.</x-developers.field>
            <x-developers.field name="packs[].title" type="string">The pack's name.</x-developers.field>
            <x-developers.field name="packs[].blurb" type="string, optional">A short description. Absent when the pack has none.</x-developers.field>
            <x-developers.field name="packs[].featured" type="boolean">Whether a moderator has featured the pack.</x-developers.field>
            <x-developers.field name="packs[].maps" type="array">The maps in the pack, in the order they were added.</x-developers.field>
            <x-developers.field name="packs[].maps[].id" type="string">The map's name, which is the same as download.springName.</x-developers.field>
            <x-developers.field name="packs[].maps[].title" type="string">The map's display name, or its name when it has none.</x-developers.field>
            <x-developers.field name="packs[].maps[].download" type="object">Always <x-developers.inline>{{ '{ "kind": "map", "springName": "<map name>" }' }}</x-developers.inline>. The hub holds no archives or download addresses, so this is a name to search for.</x-developers.field>
            <x-developers.field name="packs[].maps[].filename" type="string, optional">The archive's filename, where the hub's catalog holds one.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <p class="text-sm text-neutral-400">
            This example is constructed from the code, not captured. The hub it was written on had
            no map packs.
        </p>
        <x-developers.code label="Example response">{{ $mapPacksExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['mapPacks']" />
    </x-developers.section>

    <x-developers.section id="map-lookup" title="Look up maps" path="POST /api/v1/maps/lookup">
        <p class="text-neutral-300">
            Takes a JSON body with <x-developers.inline>names</x-developers.inline>, an array of map names, and returns what the hub
            holds about each. It needs no token. A name the hub does not know, or may not publish, gets a null
            <x-developers.inline>map</x-developers.inline>.
        </p>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-map-lookup</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="results" type="array">One result for each name in the request, in the same order.</x-developers.field>
            <x-developers.field name="results[].map_name" type="string">The name from the request.</x-developers.field>
            <x-developers.field name="results[].map" type="object or null">The map's facts, or null when the hub has no published map of that name.</x-developers.field>
            <x-developers.field name="results[].map.map_version" type="string or null">The map's version, null when the catalogue has none.</x-developers.field>
            <x-developers.field name="results[].map.archive_filename" type="string or null">The archive's filename, null when the catalogue has none.</x-developers.field>
        </x-developers.fields>
    </x-developers.section>

    <x-developers.section id="map-by-slug" title="Find a map by its page address" path="GET /api/v1/maps/by-slug/[slug]">
        <p class="text-neutral-300">
            Turns the slug in a map page address, such as <x-developers.inline>comet-catcher-1-8</x-developers.inline>
            in <x-developers.inline>{{ $origin }}/map/comet-catcher-1-8</x-developers.inline>, into the map's
            name and the facts the hub holds for it. It needs no token. A slug with a hash on the end works the
            same, because the slug is matched exactly as the page address shows it.
        </p>
        <p class="text-neutral-300">
            A slug the hub does not know answers 200 with <x-developers.inline>map_name</x-developers.inline> and
            <x-developers.inline>map</x-developers.inline> both null. So does a map the hub has taken down for licence reasons.
        </p>
        <x-developers.code label="Example request">curl {{ $origin }}/api/v1/maps/by-slug/example-map-1-0</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-map-by-slug</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="slug" type="string">The slug you sent.</x-developers.field>
            <x-developers.field name="map_name" type="string or null">The map's canonical name, or null.</x-developers.field>
            <x-developers.field name="map" type="object or null">The same entry <x-developers.inline>POST /api/v1/maps/lookup</x-developers.inline> gives for that name, or null.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response for an unknown slug</x-developers.sub>
        <x-developers.code label="Example response">{{ $mapBySlugUnknownExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['mapBySlug']" />
    </x-developers.section>

    <x-developers.section id="maps" title="List maps" path="GET /api/v1/maps">
        <p class="text-neutral-300">
            Returns one page of the map catalogue, in name order unless you pick another. It needs no token. A map the hub may
            not publish is left out. Page through it with <x-developers.inline>page</x-developers.inline> until a page comes
            back with an empty <x-developers.inline>maps</x-developers.inline> array, or until you have read
            <x-developers.inline>total</x-developers.inline> maps. To match an installed archive to a map, compare its filename with
            <x-developers.inline>archive_filename</x-developers.inline>.
        </p>
        <x-developers.code label="Example request">curl "{{ $origin }}/api/v1/maps?tag=windy&amp;sort=newest"</x-developers.code>
        <x-developers.sub>Query parameters</x-developers.sub>
        <p class="text-neutral-300">
            Every parameter is optional. A parameter the endpoint does not know, or a single value parameter sent twice, is a 400.
        </p>
        <x-developers.fields>
            <x-developers.field name="q" type="string. Default: none.">A search over map names, display names, descriptions and author names. It takes what a person types into a search box, including quoted phrases and a minus sign to exclude a word.</x-developers.field>
            <x-developers.field name="tag" type="string, may repeat. Default: none.">A tag from the tags field, such as a size band (small, medium or large). The hub lowercases it. Send it more than once for maps that have all of the tags.</x-developers.field>
            <x-developers.field name="author" type="string, may repeat. Default: none.">An author name. Spellings of one author match, so [BAR] Beherith and Beherith are the same author. Send it more than once for maps that credit all of the authors.</x-developers.field>
            <x-developers.field name="sort" type="string. Default: name.">One of {{ $mapSorts }}. newest puts the most recently added map first. featured puts featured maps first, most recently featured at the top, then the rest by name. Maps with equal sort values are in name order. Any other value is a 400.</x-developers.field>
            <x-developers.field name="page" type="integer. Default: 1.">The page to return, counting from 1, with {{ $mapPageSize }} maps to a page. A value that is not a whole number above zero is read as 1. A page above {{ $mapMaxPage }} is a 400.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-maps-list</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="page" type="number">The page this response holds.</x-developers.field>
            <x-developers.field name="page_size" type="number">How many maps fit on a page.</x-developers.field>
            <x-developers.field name="total" type="number">How many maps match the filters, across all pages.</x-developers.field>
            <x-developers.field name="maps" type="array">The maps on this page. Each has the fields below.</x-developers.field>
            <x-developers.field name="maps[].map_name" type="string">The map's name, as Spring knows it.</x-developers.field>
            <x-developers.field name="maps[].slug" type="string">The address name of the map's page, <x-developers.inline>/map/[slug]</x-developers.inline>.</x-developers.field>
            <x-developers.field name="maps[].display_name" type="string or null">A friendlier name, null when the catalogue has none.</x-developers.field>
            <x-developers.field name="maps[].width_elmos" type="number">The map's width in elmos.</x-developers.field>
            <x-developers.field name="maps[].height_elmos" type="number">The map's height in elmos.</x-developers.field>
            <x-developers.field name="maps[].start_positions" type="number">How many start positions the map has.</x-developers.field>
            <x-developers.field name="maps[].water_coverage" type="number or null">The share of the map under water, from 0 to 1. Null when the catalogue has none.</x-developers.field>
            <x-developers.field name="maps[].tags" type="array of strings">The map's tags, including the size band and any water, wind or tidal tag.</x-developers.field>
            <x-developers.field name="maps[].author_names" type="array of strings">The map's authors, in credit order.</x-developers.field>
            <x-developers.field name="maps[].featured_at" type="string or null">When a moderator featured the map, or null.</x-developers.field>
            <x-developers.field name="maps[].map_version" type="string or null">The map's version, null when the catalogue has none.</x-developers.field>
            <x-developers.field name="maps[].archive_filename" type="string or null">The archive's filename, null when the catalogue has none.</x-developers.field>
            <x-developers.field name="maps[].picture" type="object or null">The minimap, in the shape <x-developers.inline>POST /api/v1/assets/pictures</x-developers.inline> gives for a map. Null when the hub holds none.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <p class="text-sm text-neutral-400">
            This example is constructed from the code, not captured, so it names no real map.
        </p>
        <x-developers.code label="Example response">{{ $mapsExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['maps']" />
    </x-developers.section>

    <x-developers.section id="lobby-servers" title="List lobby servers" path="GET /api/v1/lobby-servers">
        <p class="text-neutral-300">
            Returns the lobby servers on the <a class="underline underline-offset-2" href="/servers">servers page</a>, ordered by
            name. It takes no parameters and is not paged. A server the hub does not list is left out. Protocol, TLS and the
            certificate setting belong to each address, so one server's addresses can differ.
        </p>
        <x-developers.code label="Example request">curl {{ $origin }}/api/v1/lobby-servers</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-lobby-servers</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="servers" type="array">The servers. Each has the fields below.</x-developers.field>
            <x-developers.field name="servers[].slug" type="string">The server's address name, which stays the same unless a moderator changes it.</x-developers.field>
            <x-developers.field name="servers[].name" type="string">The server's name.</x-developers.field>
            <x-developers.field name="servers[].description" type="string or null">Plain text, which can have line breaks.</x-developers.field>
            <x-developers.field name="servers[].website" type="string or null">A web address starting <x-developers.inline>https://</x-developers.inline> or <x-developers.inline>http://</x-developers.inline>.</x-developers.field>
            <x-developers.field name="servers[].discord" type="string or null">A Discord invite address.</x-developers.field>
            <x-developers.field name="servers[].map_service_url" type="string or null">A web address starting <x-developers.inline>https://</x-developers.inline> or <x-developers.inline>http://</x-developers.inline>, where the server's map service answers <x-developers.inline>find?category=map&amp;springname=[name]</x-developers.inline> in the springfiles format. It belongs to the server, not to one of its addresses. Null when nobody has set it.</x-developers.field>
            <x-developers.field name="servers[].page" type="string">The address of the server's page on the hub.</x-developers.field>
            <x-developers.field name="servers[].icon" type="string or null">The full address of the icon, a PNG or WebP. It changes when the picture does.</x-developers.field>
            <x-developers.field name="servers[].banner" type="string or null">The full address of the banner, in the same form as the icon.</x-developers.field>
            <x-developers.field name="servers[].addresses" type="array">Where to connect, ordered by host and then port. It can be empty, and no address is marked as the main one.</x-developers.field>
            <x-developers.field name="servers[].addresses[].host" type="string">A host name in lower case.</x-developers.field>
            <x-developers.field name="servers[].addresses[].port" type="number">The port, from 1 to 65535.</x-developers.field>
            <x-developers.field name="servers[].addresses[].protocol" type="string or null">One of {{ $protocols }}. The hub's pages call <x-developers.inline>tasserver</x-developers.inline> Uberserver. Null when the hub has not been told.</x-developers.field>
            <x-developers.field name="servers[].addresses[].tls" type="string or null"><x-developers.inline>none</x-developers.inline> for no TLS, <x-developers.inline>stls</x-developers.inline> for TLS started with STLS on a plain connection, or <x-developers.inline>direct</x-developers.inline> for TLS from the start of the connection. Null when the hub has not been told.</x-developers.field>
            <x-developers.field name="servers[].addresses[].self_signed" type="boolean">True when the server's TLS certificate is self-signed, so a client has to accept it without a certificate authority's check.</x-developers.field>
            <x-developers.field name="servers[].games" type="array">The games in the replays the hub lists from this server, most replays first. Empty when there are none.</x-developers.field>
            <x-developers.field name="servers[].games[].name" type="string">The name the replays give the game.</x-developers.field>
            <x-developers.field name="servers[].games[].shortname" type="string or null">The game's shortname on the hub, or null when the hub shows no game by that name.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <p class="text-sm text-neutral-400">
            This example is constructed, not captured. The server in it does not exist.
        </p>
        <x-developers.code label="Example response">{{ $lobbyServersExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['lobbyServers']" />
    </x-developers.section>

    <x-developers.section id="auth" title="Sign in configuration" path="GET /api/v1/auth">
        <p class="text-neutral-300">
            Returns what the Coilbox desktop app needs to sign a person in to this hub. A program
            that only reads does not need it. It takes no parameters.
        </p>
        <x-developers.code label="Example request">curl {{ $origin }}/api/v1/auth</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-auth</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="asset_vocabulary" type="string">A digest of the picture encoding rules the app must follow when it uploads.</x-developers.field>
            <x-developers.field name="map_catalog" type="string">A digest of the map fact catalog the app must describe maps by.</x-developers.field>
            <x-developers.field name="providers" type="string[], optional">The sign in providers this hub offers, in the order to show them, such as <x-developers.inline>discord</x-developers.inline>.</x-developers.field>
            <x-developers.field name="email_password" type="boolean, optional">Whether email and password sign in is available.</x-developers.field>
            <x-developers.field name="endpoints" type="object">The hub's sign in endpoints, as paths on the hub: <x-developers.inline>authorize</x-developers.inline>, <x-developers.inline>token</x-developers.inline> and <x-developers.inline>logout</x-developers.inline>, each described below.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <p class="text-sm text-neutral-400">
            The two digests are the real values.
        </p>
        <x-developers.code label="Example response">{{ $authExample }}</x-developers.code>
    </x-developers.section>

    <x-developers.section id="authorize" title="Start signing in" path="GET /api/v1/auth/authorize">
        <p class="text-neutral-300">
            Open this in the person's browser. It takes <x-developers.inline>provider</x-developers.inline>,
            <x-developers.inline>redirect_to</x-developers.inline>, <x-developers.inline>code_challenge</x-developers.inline> and
            <x-developers.inline>code_challenge_method=s256</x-developers.inline>, and sends the browser to the provider. Once the person
            has signed in, the hub sends the browser on to <x-developers.inline>redirect_to</x-developers.inline> with a one-time
            <x-developers.inline>code</x-developers.inline>. <x-developers.inline>redirect_to</x-developers.inline> must be
            <x-developers.inline>http://127.0.0.1</x-developers.inline> on some port.
        </p>
        <x-developers.code label="Example request">{{ $origin }}/api/v1/auth/authorize?provider=discord&amp;redirect_to=REDIRECT_URL&amp;code_challenge=CHALLENGE&amp;code_challenge_method=s256</x-developers.code>
    </x-developers.section>

    <x-developers.section id="token" title="Get or refresh tokens" path="POST /api/v1/auth/token">
        <p class="text-neutral-300">
            Swaps the <x-developers.inline>code</x-developers.inline> from signing in for tokens, or a refresh token for new tokens.
            Send <x-developers.inline>grant_type</x-developers.inline> in the query or the JSON body.
            With <x-developers.inline>pkce</x-developers.inline>, send <x-developers.inline>auth_code</x-developers.inline> and <x-developers.inline>code_verifier</x-developers.inline>.
            With <x-developers.inline>refresh_token</x-developers.inline>, send <x-developers.inline>refresh_token</x-developers.inline>.
            Each refresh token works once, and the answer carries the next one.
        </p>
        <x-developers.code label="Example request">curl -X POST -H "Content-Type: application/json" -d '{"refresh_token":"TOKEN"}' "{{ $origin }}/api/v1/auth/token?grant_type=refresh_token"</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="access_token" type="string">Send as <x-developers.inline>Authorization: Bearer &lt;token&gt;</x-developers.inline> on endpoints that need a signed in account.</x-developers.field>
            <x-developers.field name="refresh_token" type="string">Use once, to get the next tokens.</x-developers.field>
            <x-developers.field name="expires_in" type="number">Seconds until the access token expires.</x-developers.field>
            <x-developers.field name="user" type="object">The signed in account, in the shape Supabase Auth gave it.</x-developers.field>
        </x-developers.fields>
        <p class="text-neutral-300">
            A refused code or refresh token answers in Supabase Auth's shape, usually
            <x-developers.inline>400</x-developers.inline> with an <x-developers.inline>error_code</x-developers.inline>.
            An address may make 30 code swaps and 150 refreshes in 5 minutes.
        </p>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['token']" />
    </x-developers.section>

    <x-developers.section id="logout" title="Sign out" path="POST /api/v1/auth/logout">
        <p class="text-neutral-300">
            Ends the session an access token belongs to, so its refresh token stops working too.
            Send the access token as <x-developers.inline>Authorization: Bearer &lt;token&gt;</x-developers.inline> and no body.
            The answer is <x-developers.inline>204</x-developers.inline> with no body when the session ended, or had already ended.
            Refresh an expired access token before signing out with it.
        </p>
        <x-developers.code label="Example request">curl -X POST -H "Authorization: Bearer $TOKEN" {{ $origin }}/api/v1/auth/logout</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['logout']" />
    </x-developers.section>

    <x-developers.section id="profile" title="Get the signed in account's name" path="GET /api/v1/profile">
        <p class="text-neutral-300">
            Returns the display name of the account that owns an access token. It takes no
            parameters. Send the token as <x-developers.inline>Authorization: Bearer &lt;token&gt;</x-developers.inline>. The
            answer is never cached.
        </p>
        <x-developers.code label="Example request">curl -H "Authorization: Bearer $TOKEN" {{ $origin }}/api/v1/profile</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="display_name" type="string or null">The account's display name, or null if it has none.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['profile']" />
    </x-developers.section>

    <x-developers.section id="player-claims" title="Claim a player page" path="POST /api/v1/players/claims">
        <p class="text-neutral-300">
            Claims a player's page for the account that owns an access token. Coilbox sends it for the account it is signed in
            to a lobby server as, because the hub cannot check a lobby sign in itself. Send the token as
            <x-developers.inline>Authorization: Bearer &lt;token&gt;</x-developers.inline> and a JSON body. The answer is never cached.
        </p>
        <p class="text-neutral-300">
            The first claim on an account is accepted at once, and moderators can see it. A claim on an account somebody else
            claimed, or is waiting for, waits for a moderator. Claiming again changes nothing and says where the claim stands.
            The owner of a claimed page hides it, hides their old names, turns off the link to their hub profile or removes
            the claim, on the page itself.
        </p>
        <x-developers.sub>Request body</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="host" type="string">The lobby server's host name, as Coilbox connected to it. Case and a trailing dot do not matter.</x-developers.field>
            <x-developers.field name="port" type="number">The port, from 1 to 65535. Digits in a string are also taken.</x-developers.field>
            <x-developers.field name="account" type="number">The account number the lobby server gave the signed in user, above 0. Digits in a string are also taken.</x-developers.field>
        </x-developers.fields>
        <x-developers.code label="Example request">curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"host":"lobby.example.org","port":8200,"account":4001}' {{ $origin }}/api/v1/players/claims</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="state" type="string"><x-developers.inline>claimed</x-developers.inline> when the claim stands, or <x-developers.inline>waiting</x-developers.inline> when it waits for a moderator.</x-developers.field>
            <x-developers.field name="page" type="string or null">The player's page, where the owner changes what it shows. Null when the server has no address name, so has no player pages yet. Until somebody shares a replay of the player, the page answers 404 and says the hub has no replays of them, with the owner's settings below.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['player-claims']" />
    </x-developers.section>

    <x-developers.section id="container" title="Get an item's container" path="GET /i/[id]">
        <p class="text-neutral-300">
            Returns the item itself, in the format Coilbox imports. The address does not change
            for the life of the item, which is why Import links use it. The shape of the body
            depends on the item's kind and is the format the Coilbox app reads.
        </p>
        <x-developers.code label="Example request">curl {{ $origin }}/i/{{ $firstId }}</x-developers.code>
        <x-developers.sub>Example response</x-developers.sub>
        <x-developers.code label="Example response">{{ $containerExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['container']" />
    </x-developers.section>

    <x-developers.section id="export" title="Export the gallery" path="GET /export">
        <p class="text-neutral-300">
            Returns every public item, with its container, as one JSON file. It takes no parameters
            and is not paged. Withdrawn items are not in it.
        </p>
        <x-developers.code label="Example request">curl -o coilbox-hub.json {{ $origin }}/export</x-developers.code>
        <x-developers.sub>Response</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="format" type="string">Always <x-developers.inline>coilbox-hub-export</x-developers.inline>.</x-developers.field>
            <x-developers.field name="version" type="number">Currently <x-developers.inline>1</x-developers.inline>.</x-developers.field>
            <x-developers.field name="count" type="number">How many items the file holds.</x-developers.field>
            <x-developers.field name="items" type="array">The items, newest first. Each has the item fields above except <x-developers.inline>featured_at</x-developers.inline>, and in place of <x-developers.inline>container_url</x-developers.inline> it has <x-developers.inline>container</x-developers.inline>, the body of the container endpoint, and <x-developers.inline>updated_at</x-developers.inline>, a timestamp of the last edit.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <p class="text-sm text-neutral-400">
            Trimmed. The real response lists every item, and here the second one is removed while
            <x-developers.inline>count</x-developers.inline> still reads 2.
        </p>
        <x-developers.code label="Example response">{{ $exportExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['export']" />
    </x-developers.section>

    <x-developers.section id="feed" title="Atom feed" path="GET /feed.xml">
        <p class="text-neutral-300">
            Returns the {{ $feedEntries }} newest items as an Atom feed, for a feed reader or a chat
            channel. The response is XML, not JSON. Each entry links to the item's page on the hub.
        </p>
        <x-developers.code label="Example request">curl "{{ $origin }}/feed.xml?kind=preset"</x-developers.code>
        <x-developers.sub>Query parameters</x-developers.sub>
        <x-developers.fields>
            <x-developers.field name="kind" type="string. Default: none, so every kind.">One of {{ $kinds }}. Leave it out or empty for all kinds. Unlike the items endpoint, the feed takes one kind, and ignores other parameters.</x-developers.field>
        </x-developers.fields>
        <x-developers.sub>Example response</x-developers.sub>
        <p class="text-sm text-neutral-400">Trimmed to one entry. A feed holds up to {{ $feedEntries }}.</p>
        <x-developers.code label="Example response">{{ $feedExample }}</x-developers.code>
        <x-developers.sub>Errors</x-developers.sub>
        <x-developers.errors :rows="$apiErrors['feed']" />
    </x-developers.section>

    <x-developers.section id="paging" title="Paging">
        <p class="text-neutral-300">
            The items and maps endpoints are paged. An items page holds up to {{ $pageSize }} items and a maps
            page up to {{ $mapPageSize }} maps. The page sizes are fixed and there is no parameter to change them.
        </p>
        <p class="text-neutral-300">
            Ask for a page with <x-developers.inline>page</x-developers.inline>, counting from 1. The response tells you
            where you are: <x-developers.inline>page</x-developers.inline>, <x-developers.inline>page_size</x-developers.inline> and
            <x-developers.inline>total</x-developers.inline>, the number of items or maps that match across all pages. There is more
            to read when <x-developers.inline>page * page_size</x-developers.inline> is less than <x-developers.inline>total</x-developers.inline>. The
            last page is <x-developers.inline>ceil(total / page_size)</x-developers.inline>.
        </p>
        <p class="text-neutral-300">
            A page past the end is not an error. It returns status 200 with an empty
            <x-developers.inline>items</x-developers.inline> or <x-developers.inline>maps</x-developers.inline> array and the same <x-developers.inline>total</x-developers.inline>. The exception is a
            page above {{ $maxPage }} for items or {{ $mapMaxPage }} for maps, which is a 400 because no page that high can hold a
            result.
        </p>
        <p class="text-neutral-300">
            Worked example with made up numbers. A request without a <x-developers.inline>page</x-developers.inline> returns
            <x-developers.inline>{{ '"page": 1, "page_size": '.$pageSize.', "total": 50' }}</x-developers.inline>. Since 1 * {{ $pageSize }} is
            less than 50, there is more. Pages 2 and 3 follow. Page 2 holds {{ $pageSize }} items. Page 3
            holds the last 2, and 3 * {{ $pageSize }} is not less than 50, so you stop.
        </p>
        <x-developers.code label="Example requests">curl "{{ $origin }}/api/v1/items?page=2"
curl "{{ $origin }}/api/v1/items?page=3"</x-developers.code>
        <p class="text-neutral-300">
            Items are ordered live, so a page is a window on a list that changes. An item published
            between two of your requests moves the items below it down, and you can see one twice.
        </p>
    </x-developers.section>

    <x-developers.section id="errors" title="Errors">
        <p class="text-neutral-300">
            The JSON endpoints report an error as a status code and a body of the form
            <x-developers.inline>{{ '{ "error": "<message>" }' }}</x-developers.inline>. Read the status code first. The message is for
            people and its wording can change. Each endpoint above lists the errors it can return.
        </p>
        <p class="text-neutral-300">
            The feed is the exception: its error is plain text.
        </p>
    </x-developers.section>

    <x-developers.section id="caching" title="Caching and limits">
        <p class="text-neutral-300">
            A successful response carries a <x-developers.inline>Cache-Control</x-developers.inline> header with a lifetime. An error
            response carries one with <x-developers.inline>no-store</x-developers.inline> or <x-developers.inline>no-cache</x-developers.inline>. The lifetimes are:
        </p>
        <ul class="flex flex-col gap-1 text-sm text-neutral-300">
            <li><x-developers.inline>/api/v1/items</x-developers.inline>, <x-developers.inline>/api/v1/items/[id]</x-developers.inline>, <x-developers.inline>/api/v1/games</x-developers.inline>, <x-developers.inline>/api/v1/map-packs</x-developers.inline>, <x-developers.inline>/api/v1/maps</x-developers.inline>, <x-developers.inline>/api/v1/lobby-servers</x-developers.inline> and <x-developers.inline>/i/[id]</x-developers.inline>: 60 seconds.</li>
            <li><x-developers.inline>/export</x-developers.inline>: 300 seconds.</li>
            <li><x-developers.inline>/api/v1/auth</x-developers.inline>: 86400 seconds, one day.</li>
            <li><x-developers.inline>/feed.xml</x-developers.inline>: 3600 seconds in a shared cache, such as a CDN, which can serve the old copy for up to 86400 seconds more while it fetches a new one. The hub builds each feed at most once an hour, and again as soon as someone publishes, edits or withdraws an item.</li>
        </ul>
        <p class="text-neutral-300">
            There is no rate limit on these endpoints in the hub's code, and no published limit.
            Please cache what you fetch and do not request an endpoint more often than its cache
            lifetime above.
        </p>
        <p class="text-neutral-300">
            The <x-developers.inline>/api/v1</x-developers.inline> endpoints, <x-developers.inline>/i/[id]</x-developers.inline> and
            <x-developers.inline>/export</x-developers.inline> send <x-developers.inline>Access-Control-Allow-Origin: *</x-developers.inline>, so a
            browser page on any origin can call them. The feed does not send CORS headers.
        </p>
    </x-developers.section>

    <x-developers.section id="private" title="Private endpoints">
        <p class="text-neutral-300">
            The hub has other endpoints that the Coilbox desktop app uses to publish items and to
            send pictures, map facts and game facts. They are private to the app. They are not
            documented here and are not supported for other clients.
        </p>
    </x-developers.section>
</main>
@endsection
