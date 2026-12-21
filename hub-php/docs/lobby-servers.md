# Lobby servers

`GET /api/v1/lobby-servers` gives Coilbox the lobby servers the hub lists, with their branding and how to connect (#810). It needs no sign in, takes no parameters and is not paged.

## Which servers are returned

The same ones as `/servers`: a server moderators have not unlisted, with an address name (slug). A server with no slug has no page, so it is left out until a moderator gives it one. Servers are ordered by name.

## Response

```json
{
  "format": "coilbox-hub-lobby-servers",
  "version": 1,
  "servers": [
    {
      "slug": "example",
      "name": "Example Server",
      "description": "A short text about the server.",
      "website": "https://example.org/",
      "discord": null,
      "map_service_url": "https://maps.example.org/find",
      "page": "https://hub.coilbox.org/servers/example",
      "icon": "https://hub.coilbox.org/assets/lobby-servers/1/icon/0000000000000000000000000000000000000000000000000000000000000000",
      "banner": null,
      "addresses": [
        {
          "host": "lobby.example.org",
          "port": 443,
          "protocol": "tachyon",
          "tls": "direct",
          "self_signed": false
        },
        {
          "host": "lobby.example.org",
          "port": 8200,
          "protocol": "tasserver",
          "tls": "stls",
          "self_signed": true
        }
      ],
      "games": [{ "name": "Example Game", "shortname": "example" }]
    }
  ]
}
```

| Field | Type | Meaning |
| --- | --- | --- |
| `slug` | string | The server's address name. It stays the same unless a moderator changes it. |
| `name` | string | The server's name. |
| `description` | string or null | Plain text, which can have line breaks. |
| `website` | string or null | A web address starting `https://` or `http://`. |
| `discord` | string or null | A Discord invite address. |
| `map_service_url` | string or null | A web address starting `https://` or `http://`, where the server's map service answers `find?category=map&springname=<name>` in the springfiles format. It belongs to the server, not to one of its addresses. Only moderators set it. A client built before this field existed ignores it, and a client reading an older hub sees it missing, which it should treat as null. |
| `page` | string | The server's page on the hub. |
| `icon`, `banner` | string or null | Full address of a PNG or WebP on the hub. The address ends in the hash of the picture, so it changes when the picture does. |
| `addresses` | array | Where to connect, ordered by host and then port. It can be empty. No address is marked as the main one. |
| `addresses[].host` | string | Lower case, with no trailing dot. |
| `addresses[].port` | number | 1 to 65535. |
| `addresses[].protocol` | string or null | `tasserver` (the hub's pages call it Uberserver), `tachyon` or `zerok`, as in Coilbox's `src/lobby-servers/config.ts`. |
| `addresses[].tls` | string or null | `none`, `stls` (TLS started with STLS on a plain connection) or `direct` (TLS from the first byte). |
| `addresses[].self_signed` | boolean | The server's TLS certificate is self-signed. This is Coilbox's `allowSelfSigned`. |
| `games` | array | Games in the hub's listed replays from this server, most replays first. |
| `games[].name` | string | The name the replays give the game. |
| `games[].shortname` | string or null | The game's shortname on the hub, or null when the hub shows no game by that name. |

`description`, `website`, `discord`, `map_service_url`, `icon` and `banner` are null when nobody has set them. `protocol` and `tls` are null on an address when nobody has set them. `protocol`, `tls` and `self_signed` are stored for each address (#835), so one server's addresses can differ. `self_signed` is false until a moderator ticks it for that address.

## Caching and errors

A success carries `Cache-Control: public, max-age=60, s-maxage=60`, as `GET /api/v1/games` does. If the hub cannot read its database it answers 503 with `{"error": "The lobby servers could not be read just now."}`. A 503 is not an empty list.

The response sends `Access-Control-Allow-Origin: *`.
