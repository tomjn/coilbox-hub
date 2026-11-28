# Adding a widget listing

This is how Coilbox adds a widget listing to the hub (#711), and what the hub checks. A listing names a single file LuaUI widget that its author hosts, by the address in the file's `@updateURL` header. The hub fetches the file once to check it, keeps its size, SHA-256 and ETag, and never keeps the file.

People can also add a listing from the web, at `/widgets/new`, linked from the gallery. The checks are the same.

## The header

The header is the first line in the file that is `--`, optional spaces, `@updateURL`, one or more spaces, one address, then nothing but spaces. A byte order mark at the start of the file is ignored. Lines end at `\n`, and a `\r` before the `\n` is dropped. Only the first such line counts, and its address must start with `https://`. A line with anything else on it, such as `-- @updateURL https://example.com/a.lua (old)`, is not a header, and the search goes on to the next line.

This is the same rule as `update_url()` in `crates/coilbox-springlua/src/widget.rs` in Coilbox. The hub's copy is `App\Domain\Widgets\WidgetFile::updateUrl()`. Change both together.

## Adding a listing

`POST /api/v1/widgets` with the signed in user's bearer token, the same one Coilbox sends to `POST /api/v1/maps`, and a JSON body:

```json
{
  "source_url": "https://gist.githubusercontent.com/someone/abc123/raw/unit_ranges.lua",
  "games": ["byar"],
  "title": "Unit ranges",
  "description": "Draws weapon ranges around selected units",
  "author": "Someone",
  "licence": "GNU GPL, v2 or later"
}
```

| Field | What it is |
|---|---|
| `source_url` | The address in the file's `@updateURL` header, exactly as written there. At most 512 characters. |
| `games` | A list of at least one game shortname, as `GET /api/v1/widgets/{id}` gives them. Repeats are ignored. |
| `title` | The widget's `name` from `GetInfo()`. Required, 1 to 120 characters after trimming. |
| `description` | Its `desc`. Optional, at most 2000 characters. Empty or null is no description. |
| `author` | Its `author`. Required, 1 to 256 characters after trimming. |
| `licence` | Its `license`. Optional, at most 256 characters. |

The hub checks the body, the address, the games and whether the address is taken before it fetches anything.

### The answer

A new listing is `201` with the same fields as `GET /api/v1/widgets/{id}`, and `page_url`, the listing's page on the hub:

```json
{
  "id": "6f1c2d3e-4b5a-4c6d-8e7f-901a2b3c4d5e",
  "source_url": "https://gist.githubusercontent.com/someone/abc123/raw/unit_ranges.lua",
  "title": "Unit ranges",
  "description": "Draws weapon ranges around selected units",
  "author": "Someone",
  "licence": "GNU GPL, v2 or later",
  "games": ["byar"],
  "sha256": "77ab12c4d0e9f8a7b6c5d4e3f2a1b0c9d8e7f6a5b4c3d2e1f0a9b8c7d6e5f4a3",
  "size": 18234,
  "fetched_at": "2026-11-28T10:15:00Z",
  "page_url": "https://hub.coilbox.org/widget/6f1c2d3e-4b5a-4c6d-8e7f-901a2b3c4d5e"
}
```

A refusal has `error`, a sentence to show the player, and `reason`, a code to act on:

```json
{ "error": "The file's @updateURL line names https://example.com/b.lua, not this address.", "reason": "header_mismatch" }
```

| Status | `reason` | When |
|---|---|---|
| 401 | none | No bearer token, or one that is not valid. The body has only `error`, as on other routes. |
| 400 | `invalid` | The body is not a JSON object, or a field is missing, the wrong type or too long. |
| 422 | `unknown_game` | A shortname in `games` is not a game on the hub. |
| 422 | `not_https` | The address, or an address it redirects to, does not start with `https://`. |
| 422 | `private_address` | The address, or an address it redirects to, resolves to a private, loopback, link local or other address that is not public. Every redirect is checked, IPv4 and IPv6. |
| 422 | `bad_address` | The address is not one the hub fetches: not a URL, a port other than 443, or a user name or password in it. |
| 422 | `unreachable` | The connection failed, the server answered with an error status, or it redirected more than 3 times. |
| 422 | `too_large` | The file is larger than 512 KiB, the hub's ceiling on a container. |
| 422 | `not_a_widget` | The file is not UTF-8 text, or has no `GetInfo` function. |
| 422 | `no_header` | The file has no `@updateURL` header, or its first one is not `https`. |
| 422 | `header_mismatch` | The header names a different address from `source_url`. The two must be the same string. |
| 409 | `duplicate` | A listing already has this address. The answer carries it as `widget`, in the shape above, so Coilbox can link to it. |
| 409 | `taken_down` | A listing with this address was taken down by a moderator. It cannot be added again. |

## What the hub keeps

`widget.sha256` and `widget.size` are of the bytes the hub fetched. `widget.etag` is the ETag of that answer, if it had one. `fetched_at` is when it fetched them. Adding a listing does not make the signed in user its owner. A listing has no owner until a moderator approves a request to own it on the hub.
