# Adding a widget listing

This is how Coilbox adds a widget listing to the hub (#711), and what the hub checks. A listing names a single file LuaUI widget that its author hosts, by the address in the file's `@updateURL` header. The hub fetches the file once to check it, keeps its size, SHA-256 and ETag, and never keeps the file.

People can also add a listing from the web, at `/widgets/new`, linked from the gallery, `/publish` and `/add`. The checks are the same. `/widgets` redirects to the gallery's widgets.

## The header

The header is the first line in the file that is `--`, optional spaces, `@updateURL`, one or more spaces, one address, then nothing but spaces. A byte order mark at the start of the file is ignored. Lines end at `\n`, and a `\r` before the `\n` is dropped. Only the first such line counts, and its address must start with `https://`. A line with anything else on it, such as `-- @updateURL https://example.com/a.lua (old)`, is not a header, and the search goes on to the next line.

This is the same rule as `update_url()` in `crates/coilbox-springlua/src/widget.rs` in Coilbox. The hub's copy is `App\Domain\Widgets\WidgetFile::updateUrl()`. Change both together.

## Page addresses

A gist's own address and a GitHub file page are widget addresses (#725). The header names the page, the listing keeps it as `source_url`, and the hub reads the file from the page's raw address:

| Address | Kept and compared as | The hub fetches |
|---|---|---|
| `https://gist.github.com/{user}/{id}`, with or without a trailing slash, a query or an anchor | `https://gist.github.com/{user}/{id}` | `https://gist.github.com/{user}/{id}/raw` |
| `https://github.com/{owner}/{repo}/blob/{ref}/{path}`, with or without a query or an anchor | `https://github.com/{owner}/{repo}/blob/{ref}/{path}` | `https://github.com/{owner}/{repo}/raw/{ref}/{path}` |

Both the address sent and the header are put in the kept form before they are compared. The scheme, the host and `blob` must be in lower case. `{user}` is letters, digits and hyphens, and `{id}` is hexadecimal. A gist address with a revision after the id is not one of these, so the hub fetches it as it is and refuses the web page it gets.

GitHub redirects each raw address to the file. Neither uses the GitHub API. Every check below runs on the redirect and the file. The hub does not choose between a gist's files, so the widget should be the only file in the gist. If `/raw` answers with another file, that file fails the checks.

Raw file addresses, including `gist.githubusercontent.com` and `raw.githubusercontent.com` ones, are kept and fetched as they are.

This is the same rule as `widget_page()` in `crates/coilbox-springlua/src/widget.rs` in Coilbox. The hub's copy is `App\Domain\Widgets\WidgetAddress::page()`. Change both together.

## Adding a listing

`POST /api/v1/widgets` with the signed in user's bearer token, the same one Coilbox sends to `POST /api/v1/maps`, and a JSON body:

```json
{
  "source_url": "https://gist.github.com/someone/abc123",
  "games": [],
  "title": "Unit ranges",
  "description": "Draws weapon ranges around selected units",
  "author": "Someone",
  "licence": "GNU GPL, v2 or later"
}
```

| Field | What it is |
|---|---|
| `source_url` | The address in the file's `@updateURL` header. It must be the same string, apart from what a page address above drops. At most 512 characters. |
| `games` | Optional. The games the widget was made for, as a list of shortnames as `GET /api/v1/widgets/{id}` gives them. Most widgets work in any game, so leave it out, or send `[]` or `null`, unless the author says the widget was made for particular games. Do not ask the player for games. Repeats are ignored. |
| `title` | The widget's `name` from `GetInfo()`. Required, 1 to 120 characters after trimming. |
| `description` | Its `desc`. Optional, at most 2000 characters. Empty or null is no description. |
| `author` | Its `author`. Required, 1 to 256 characters after trimming. |
| `licence` | Its `license`. Optional, at most 256 characters. |

The hub checks the body, the address, the games and whether the address is taken before it fetches anything.

A listing with no games answers `"games": []`. It was made for no particular game, and the gallery shows it under every game filter (#720).

`games` leaves out a game that is hidden on the hub, and names it again once the game is shown. A listing made only for hidden games also answers `"games": []`, but the gallery does not show it under any game filter.

### The answer

A new listing is `201` with the same fields as `GET /api/v1/widgets/{id}`, and `page_url`, the listing's page on the hub:

```json
{
  "id": "6f1c2d3e-4b5a-4c6d-8e7f-901a2b3c4d5e",
  "source_url": "https://gist.github.com/someone/abc123",
  "title": "Unit ranges",
  "description": "Draws weapon ranges around selected units",
  "author": "Someone",
  "licence": "GNU GPL, v2 or later",
  "games": [],
  "sha256": "77ab12c4d0e9f8a7b6c5d4e3f2a1b0c9d8e7f6a5b4c3d2e1f0a9b8c7d6e5f4a3",
  "size": 18234,
  "fetched_at": "2026-11-28T10:15:00Z",
  "page_url": "https://hub.coilbox.org/widget/6f1c2d3e-4b5a-4c6d-8e7f-901a2b3c4d5e"
}
```

An address-fetch refusal has `error`, a sentence to show the player that says what to check or change, and `reason`, a code to act on. Other refusals explain an invalid request or an existing listing. The wording of `error` can change, so match on `reason`:

```json
{ "error": "The file's @updateURL line names https://example.com/b.lua, but you gave a different address. Make the line and the address the same.", "reason": "header_mismatch" }
```

| Status | `reason` | When |
|---|---|---|
| 401 | none | No bearer token, or one that is not valid. The body has only `error`, as on other routes. |
| 400 | `invalid` | The body is not a JSON object, or a field is missing, the wrong type or too long. |
| 422 | `unknown_game` | A shortname in `games` is not a game on the hub. Leave out a game the hub does not have. Its author can add it from the listing's edit page once it is on the hub. |
| 422 | `not_https` | The address, or an address it redirects to, does not start with `https://`. |
| 422 | `private_address` | The address, or an address it redirects to, resolves to a private, loopback, link local or other address that is not public. Every redirect is checked, IPv4 and IPv6. |
| 422 | `bad_address` | The address is not one the hub fetches: not a URL, a port other than 443, or a user name or password in it. |
| 422 | `unreachable` | The connection failed, the server answered with an error status, or it redirected more than 3 times. |
| 422 | `too_large` | The file is larger than 512 KiB, the hub's ceiling on a container. |
| 422 | `not_a_widget` | The address answered with a web page (its first character, after any white space, is `<`), or the file is not UTF-8 text or has no `GetInfo` function. |
| 422 | `no_header` | The file has no `@updateURL` header, or its first one is not `https`. |
| 422 | `header_mismatch` | The header names a different address from the one given. The two must be the same string in the kept form above. |
| 409 | `duplicate` | A listing already has this address. The answer carries it as `widget`, in the shape above, so Coilbox can link to it. |
| 409 | `taken_down` | A listing with this address was taken down by a moderator. It cannot be added again. |

## Counting installs

Coilbox sends `POST /api/v1/widgets/{id}/installed` once a widget from a listing has been installed. It takes no body and no token, and the answer is `204` with no body. A listing that does not exist, or was taken down, is a `404` with `{ "error": "Widget not found." }`. The route answers `OPTIONS` like the other API routes.

The hub counts one install per listing, per network, per day. It keeps no address or identifier, and leaves crawlers out. The count shows on the hub's stats page for moderators. A copy of Coilbox should send the ping once and ignore the answer.

## What the hub keeps

`widget.sha256` and `widget.size` are of the bytes the hub fetched. `widget.etag` is the ETag of that answer, if it had one. `fetched_at` is when it fetched them. Adding a listing does not make the signed in user its owner. A listing has no owner until a moderator approves a request to own it on the hub.

## Fetching again

`php artisan widgets:fetch` fetches every listed widget's address again (#712). The scheduler runs it every day at 03:00 UTC. The listing's owner, or a moderator, can also press "Fetch now" on its page, once a minute for each listing. A listing that was taken down is not fetched.

Each fetch applies the same checks as adding a listing, reads a page address from its raw address, and sends the kept ETag as `If-None-Match`. A `304` answer is a good fetch of the same file.

- A good fetch updates `sha256`, `size`, `etag` and `fetched_at`. The title, description and other details stay as they are.
- A failed fetch leaves those, and `source_url`, as they were. The listing stays up, and its page says the source could not be reached, from the first failure after the last good fetch.
- A file whose `@updateURL` header names another address has moved. The hub fetches the new address, and `source_url` changes to it once that file passes the checks. It follows one move at a time. If the new address fails, or another listing has or had it, the listing keeps the old one and the fetch counts as failed.

So `sha256`, `size`, `fetched_at` and `source_url` in the API answers can change after a listing is added. The answers do not say whether the last fetch failed.

## Widgets in the item list

`GET /api/v1/items` lists widgets beside items, in the gallery's order, when the request has `widgets=1` or a `kind=widget`. Without either it lists items only, because copies of Coilbox from before widgets open every row as an item. `widgets` takes only `1`. Anything else is a 400.

A widget row has the item summary's fields. `kind` is `widget`, `mode`, `map_name`, `author_id` and `featured_at` are null, and `tags` is empty. `author_name` is the listing's author. `game_name` and `game_key` are set only when the widget is for exactly one game. Two more fields follow:

- `image_url` is the full address of the listing's picture, or null when it has none.
- `widget_url` is the listing's `GET /api/v1/widgets/{id}` address, which Coilbox reads to add it.

`total` counts the widgets too. A map, tag or account filter leaves widgets out, as on the gallery.
