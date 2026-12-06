# Unit icons

The hub keeps the small icon the engine draws for each unit on a zoomed out map, so a replay page can draw units as icons rather than rectangles (#896). Coilbox reads the icons from the game archive and sends them in two parts (tomjn/coilbox#5636):

1. With a game's facts on `POST /api/v1/games/facts`, each unit's icon type name and the game's list of icon types with their sizes.
2. With the game's other pictures on `POST /api/v1/assets/upload`, one picture for each icon type.

A replay page reads them back from `GET /api/v1/games/{shortname}/icons`.

## Facts

Two optional fields, so a Coilbox that sends neither still works.

```json
{
  "format": "coilbox-hub-games",
  "version": 1,
  "shortname": "BYAR",
  "release": "test-1234",
  "iconTypes": [
    { "name": "armcom", "size": 1.5 },
    { "name": "default", "size": 1 }
  ],
  "units": [
    { "name": "armcom", "fullName": "Commander", "iconType": "armcom" }
  ]
}
```

| Field | Type | Meaning |
| --- | --- | --- |
| `iconTypes` | array or null | Every icon type the game defines. When sent, it replaces the icon types the hub holds for the game, and an empty array removes them all. When absent or null, the hub keeps what it holds. At most 2000 entries. |
| `iconTypes[].name` | string | The icon type's name, 1 to 128 characters after trimming. Each name appears once. |
| `iconTypes[].size` | number | The game's size for the icon type, a multiplier on the engine's base icon size. Stored as sent. |
| `units[].iconType` | string or null | The name of the unit's icon type, 1 to 128 characters after trimming. Absent or null means the submission says nothing about the unit's icon, and the hub keeps the one it holds. |

The response is unchanged. Icon types get no entries in `results`, and a field that breaks the rules above refuses the whole request with a 400 naming it.

A unit's `iconType` is part of the digest the hub works out over its facts, so a unit that gains or changes its icon type is `accepted`. A unit sent without one digests as it did before this field existed.

## Pictures

An icon type's picture is a new kind of picture, keyed on `icon`. It goes through `POST /api/v1/assets/have` and `POST /api/v1/assets/upload` as unit, map and faction pictures do, with these fields in place of `unit_name`:

```json
{ "keyed_on": "icon", "game": "BYAR", "icon_type": "armcom", "variant": "icon", "source_hash": "...", "...": "..." }
```

| Field | Type | Meaning |
| --- | --- | --- |
| `keyed_on` | string | `icon`. |
| `game` | string | The game's shortname. |
| `icon_type` | string | The icon type's name, as sent in `iconTypes`. 1 to 128 characters. |
| `variant` | string | Always `icon`. |

The picture class is `icon`. Coilbox adds it to `classes` in `shared/asset-vocabulary.json`, with the values below, and the hub takes it from there once `scripts/sync-vendor.ts` copies the file. Until then the hub holds the same values in `Asset::ICON_CLASS`, so the vendored file stays a byte copy and its digest still matches Coilbox's.

```json
"icon": {
  "keyedOn": "icon",
  "mime": "image/webp",
  "encodeProfile": "webp-lossless-128",
  "lossless": true,
  "quality": null,
  "maxEdgePx": 128,
  "maxBytes": 65536,
  "square": false,
  "minBitDepth": null,
  "grayscale": false
}
```

That is a lossless WebP (`image/webp`, encode profile `webp-lossless-128`) at most 128 pixels on its longest edge. In Metal Factions, TA Recoil, Splinter Faction and TAP, 133 of 139 icon pictures are 128 pixels square and the rest are up to 143. Scale a larger one down to fit. Send the picture as the game draws it, white or grey, and the replay page tints it in each player's colour.

- Send the facts first. An upload for an icon type the game does not list is refused with a 404.
- The game's owner skips the moderation queue, as for the game's unit pictures. Anybody else's upload waits for a moderator.
- `POST /api/v1/assets/pictures` does not answer for icons, as it does not for faction logos. Read them from the route below.

## Reading a game's icons

`GET /api/v1/games/{shortname}/icons` answers with the game's icon types, their pictures and which unit uses which. No token is needed.

```json
{
  "format": "coilbox-hub-game-icons",
  "version": 1,
  "shortname": "BYAR",
  "icon_types": [
    { "name": "armcom", "size": 1.5, "picture": { "url": "https://...", "width": 128, "height": 128 } },
    { "name": "default", "size": 1, "picture": null }
  ],
  "units": { "armcom": "armcom" }
}
```

| Field | Type | Meaning |
| --- | --- | --- |
| `icon_types` | array | Every icon type the hub holds for the game, sorted by name. |
| `icon_types[].picture` | object or null | The approved picture, or null when the hub holds none yet or it waits for a moderator. |
| `units` | object | Unit name to icon type name, for every unit the game still has that has an icon type. |

The answer may be cached for 60 seconds. A game the hub does not hold, or one hidden from the caller, answers 404 with `{"error": "No such game."}`. A failed read answers 503.
