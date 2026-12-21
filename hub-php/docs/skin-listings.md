# Adding a skin listing

This is how Coilbox adds and reads a skin listing on the hub (#974), and what the hub checks. A listing names a skin by the GitHub repo its author publishes it from. The hub reads the `skin.json` file in the repo's latest release, and keeps the file's text fields, size, SHA-256 and ETag. It stores none of the skin's files.

## The release

The hub fetches `https://github.com/{repo}/releases/latest/download/skin.json`. It does not use the GitHub API. GitHub's "latest" release leaves out drafts and pre-releases.

The hub follows up to 3 redirects, and every one must be `https` and lead to a public address. It reads at most 512 KiB.

## skin.json

The file must be a JSON object, in UTF-8 with no byte order mark.

| Key | What the hub does with it |
|---|---|
| `version` | Required. The number `1`. |
| `name` | Required. A string with something in it, at most 120 characters. It is the listing's `title`. |
| `description` | Taken when it is a string, at most 2000 characters. |
| `author` | Taken when it is a string, at most 256 characters. |
| `licence` | Taken when it is a string, at most 256 characters. |

Text is trimmed. A `description`, `author` or `licence` that is missing, empty or not a string is null in the answers. The hub ignores every other key.

## Adding a listing

`POST /api/v1/skins` with the signed in user's bearer token, the same one Coilbox sends to `POST /api/v1/maps`, and a JSON body:

```json
{ "repo": "someone/core-prime" }
```

`repo` is `owner/name`, not an address. Each part is letters, digits, `_`, `.` and `-`, and neither part is `.` or `..`. At most 512 characters. Spaces around it are trimmed.

The hub checks the body, the repo's name and whether the repo is taken before it fetches anything.

### The answer

A new listing is `201` with the same body as `GET /api/v1/skins/{id}`.

A refusal has `error`, a sentence to show the player, and `reason`, a code to act on. The wording of `error` can change, so match on `reason`:

```json
{ "error": "skin.json needs a \"name\".", "reason": "not_a_skin" }
```

| Status | `reason` | When |
|---|---|---|
| 401 | none | No bearer token, or one that is not valid. The body has only `error`, as on other routes. |
| 400 | `invalid` | The body is not a JSON object, `repo` is missing or not `owner/name`, or a text field in `skin.json` is too long. |
| 422 | `unreachable` | The repo has no release, or the release has no `skin.json`. Also when GitHub could not be reached, answered with an error, or redirected somewhere the hub will not follow. |
| 422 | `too_large` | `skin.json` is larger than 512 KiB. |
| 422 | `not_a_skin` | `skin.json` is not a JSON object, its `version` is not `1`, or it has no `name`. |
| 409 | `duplicate` | A listing already has this repo. Repo names are compared without regard to case. The answer carries the listing as `skin`, in the shape below. |
| 409 | `taken_down` | A moderator removed the listing with this repo. It cannot be added again. Repo names are compared without regard to case. The answer carries no `skin`. |

Adding a listing does not make the signed in user its owner.

## Reading a listing

`GET /api/v1/skins/{id}` needs no token:

```json
{
  "id": "6f1c2d3e-4b5a-4c6d-8e7f-901a2b3c4d5e",
  "repo": "someone/core-prime",
  "title": "Core Prime",
  "description": "A dark red command console with an animated title screen.",
  "author": "someone",
  "licence": "MIT",
  "image_url": null,
  "page_url": "https://hub.coilbox.org/skin/6f1c2d3e-4b5a-4c6d-8e7f-901a2b3c4d5e"
}
```

| Field | What it is |
|---|---|
| `id` | The listing's id, a UUID. |
| `repo` | `owner/name`, in the case it was added with. |
| `title` | The `name` from `skin.json`. |
| `description`, `author`, `licence` | From `skin.json`, or null. |
| `image_url` | The full address of the listing's picture, a PNG or WebP, or null. The address changes when the picture does. |
| `page_url` | The listing's page on the hub (#975). |

A listing that does not exist, or was removed, is a `404` with `{ "error": "Skin not found." }`.

## Counting installs

Coilbox sends `POST /api/v1/skins/{id}/installed` once a skin from a listing has been installed. It takes no body and no token, and the answer is `204` with no body. A listing that does not exist, or was removed, is a `404` with `{ "error": "Skin not found." }`. The route answers `OPTIONS` like the other API routes.

The hub counts one install per listing, per network, per day. It keeps no address or identifier, and leaves crawlers out. The count shows on the hub's stats page for moderators. A copy of Coilbox should send the ping once and ignore the answer.

## Keeping a listing current

The hub reads each listed skin's `skin.json` again once a day, at 03:00 UTC (#976). `php artisan skins:fetch` does the same by hand, and `--dry-run` fetches and writes nothing. The listing's owner and moderators can also press "Fetch now" on its page, at most once a minute for each listing.

The hub sends the ETag of the last file it kept as `If-None-Match`. A `304`, or the same file again, leaves the text as it was. A changed file replaces all of `title`, `description`, `author` and `licence`, so a key the new file leaves out becomes null.

When the file cannot be read, or the hub refuses it for a reason it would refuse a new listing, the listing stays listed with the last good text. The listing's page tells its owner and moderators why, and since when. The next good fetch clears that. No API answer says a fetch failed.

## Ownership and the picture

A listing has no owner until a moderator approves a request (#977). A signed in person asks from the listing's page, with an optional note, and has one open request for each listing. Moderators decide on `/moderation/ownership`. Approving makes the requester the only owner.

The owner, or a moderator, adds, replaces and removes one picture at `/skin/{id}/edit`. It is a PNG or WebP of at most 512 KiB, shown cropped to 3 by 2, and served at `/assets/skins/{id}/{sha256}`. The text always comes from `skin.json`, so an author changes it there. There is no API for ownership or pictures.

## Reporting and removing

A signed in person reports a skin from its page, with a reason of at most 1000 characters (#978). While a skin has an open report, a second one is dropped. Moderators decide on `/moderation`. There is no API for reports.

A moderator removes a listing from its page or from a report, which upholds every open report on it. A listing is `listed` or `removed`. A removed listing:

- is left out of the gallery, the home page and `GET /api/v1/items`
- is a `404` on its page, its link preview card, its picture and `GET /api/v1/skins/{id}`
- is not fetched again
- keeps its repo taken, so adding it is refused with `taken_down`
- keeps its owner and picture, and has its open ownership requests hidden

Moderators can still open its page, and restore it from there. Restoring lists it as it was and reopens the reports its removal upheld, taking back the reporters' points, as restoring a gallery item does. Removals and restores are on `/moderation/trail`. Removing a listing does nothing to copies of the skin players have already installed.

## On the web

A person adds a listing from `/skins/new` (#975), which takes `owner/name` or the repo's GitHub address. `/skins` redirects to the gallery filtered to skins. Skins are also in the unfiltered gallery and the home page's newest row.

## Skins in the item list

`GET /api/v1/items` lists skins only when the request has a `kind=skin`, because copies of Coilbox from before skins open every row as an item. `widgets=1` does not add skins. Repeat `kind` to list other kinds with them, such as `kind=widget&kind=skin`. They come in one order.

A skin row has the item summary's fields. `kind` is `skin`, and `mode`, `game_name`, `game_key`, `map_name`, `author_id` and `featured_at` are null. `tags` is empty. `description` and `author_name` are empty strings when the listing has none. `created_at` is when the listing was added. Two more fields follow:

- `image_url` is the full address of the listing's picture, or null when it has none.
- `skin_url` is the listing's `GET /api/v1/skins/{id}` address.

`total` counts the skins too. `q` matches the title and description, and `author` the listing's author. A skin is for no particular game, so a `game` filter keeps it. A `map`, `tag` or `account` filter leaves skins out.
