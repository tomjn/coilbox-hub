# Player claims

`POST /api/v1/players/claims` claims a player page for the signed in hub user (#797). Coilbox sends it from the lobby account settings, for the account it is signed in to that lobby server as (tomjn/coilbox#5580). The hub cannot check a lobby sign in, so it takes Coilbox's word, and moderators see every claim that stands or waits.

## Request

Send the user's access token as `Authorization: Bearer <token>`, as the replay uploads do. An autohost key is refused.

```json
{ "host": "lobby.example.org", "port": 8200, "account": 4001 }
```

| Field | Type | Meaning |
| --- | --- | --- |
| `host` | string | The lobby server's host name, as Coilbox connected to it. Case and one trailing dot do not matter. |
| `port` | number | 1 to 65535. Digits in a string are also taken. |
| `account` | number | The `userId` the lobby server gave the signed in user, above 0. Digits in a string are also taken. |

The hub finds the server that holds this host and port, as `/players/lookup` does.

## Response

```json
{ "state": "claimed", "page": "https://hub.coilbox.org/players/example/4001" }
```

| Field | Type | Meaning |
| --- | --- | --- |
| `state` | string | `claimed` when the claim stands, `waiting` when it waits for a moderator. |
| `page` | string or null | The player's page, where the owner changes what it shows. Null when the server has no address name, so has no player pages yet. |

- The first claim on an account is `claimed` at once, and listed for moderators under "Player pages" on `/moderation/ownership`.
- A claim on an account somebody else holds, or that somebody else is waiting for, is `waiting`. So is a claim on an account a moderator took from the same user before. A moderator approves it, which removes the claim that stood, or declines it.
- Claiming again changes nothing and answers where the claim stands.
- A claim on an account with no shared replay yet stands. Until a replay of that account is listed, the page answers 404 and says the hub has no replays of the player, with the owner's settings below.

The response is never cached (`Cache-Control: no-store`) and sends `Access-Control-Allow-Origin: *`.

## Errors

| Status | Body | When |
| --- | --- | --- |
| 400 | `{"error": "Send JSON with \"host\", \"port\" and \"account\": ..."}` | The body is not JSON, or a field is missing or not valid. Account 0 is not valid, because it means the lobby gave none. |
| 401 | `{"error": "Send an access token as \"Authorization: Bearer <token>\"."}` | No token was sent. |
| 401 | `{"error": "That access token is not valid. Sign in again and use a fresh one."}` | The token has expired or was signed out. |
| 401 | `{"error": "An autohost key can only send replays."}` | The token is an autohost key. |
| 404 | `{"error": "The hub does not know a lobby server at that address."}` | No server on the hub holds that host and port. |

## What the owner can do

On the player page, signed in to the hub as the claimant, the owner can:

- hide the page, which then says only that the player hid it
- hide their old names, so the page and the player search show only the current name
- turn off the link from the page to their hub profile
- remove the claim

Hiding changes nothing in replays. Names stay in each replay's player list, but no longer link to the page. A moderator can remove any claim from the player page, hidden or not.
