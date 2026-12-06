# Running a replay runner against the hub

This is how a replay runner takes work from the hub. A runner is a program on a spare computer. It asks the hub for a replay that needs an analysis or a track, plays the replay back in the engine, and sends the results to the hub. It also makes match stats files from the hub's kept log and listed track, with no engine run. The hub has no queue table. It works out the next replay from the replay, analysis, track, claim and failure tables each time a runner asks.

## Who can run a runner

A runner sends `Authorization: Bearer <key>` with one of these:

- A runner key. It starts `cbrn_`, and the hub keeps only its hash. It stops working when its account is banned or deleted. The owner can revoke it on their account page. There are two ways to get one:
  - `coilbox-runner login`, the preferred way. The runner signs in from its terminal and its owner approves it on the hub, as described in [Signing in from the terminal](#signing-in-from-the-terminal). Nobody copies the key.
  - Anybody signed in can make one on their account page, with a label. It is shown once. This is for autohost owners and for anybody who cannot run `login`.
- An autohost key, which starts `cbah_`. An autohost's owner can run a runner with the key they already have.

A hub access token also works on these routes, but it lasts an hour and a runner has no way to get a new one.

Both keys work on the five claim routes below, on `POST /api/v1/replays/{game_id}/analyses`, on `POST /api/v1/replays/{game_id}/tracks/uploads` and on `POST /api/v1/replays/{game_id}/stats`. A runner key is refused on every other route. An autohost key keeps the routes it has today.

Everything a runner sends counts as sent by the key's account.

## Versions

The hub holds two kinds of version in `config/hub.php`, under `runners`:

| Setting | Now | What it is |
|---|---|---|
| `logger_version`, `recorder_version` | 11, 10 | The versions the hub wants every analysis and track to be from. They are Coilbox's `LOGGER_VERSION` and `RECORDER_VERSION` on its `main`. |
| `min_logger_version`, `min_recorder_version` | 9, 5 | The oldest versions the hub still takes work from. They are the versions of the newest released runner, `runner-v0.1.0`. |
| `stats_version` | 7 | Coilbox's `STATS_VERSION`, the version of the match stats files a runner makes. |

A runner sends its own versions with each claim. A runner that sends no `stats_version` is an older runner that makes no stats files. It is offered only the first four needs, and its answers are the same as before the hub had stats needs.

- A runner below `min_logger_version` or `min_recorder_version`, or more than one below `stats_version`, gets `409` with `reason` `outdated`. It takes no work until it is updated.
- A runner between a minimum and the wanted version takes work as any other runner. It is offered `newer_analysis` only for a kept analysis older than its own logger version, and `newer_track` only for a listed track older than its own recorder version. It is never offered a replay it would send back at the same version. A runner on logger 9 and recorder 5 improves analyses from logger 8 and tracks from recorder 4. A runner on logger 10 and recorder 8 then improves those from 9 and 5.
- A runner one version behind on the stats version is never offered `newer_stats`. The needs `analysis` and `track` do not depend on the versions, and `stats` only on the runner sending a stats version.

These rules apply to the claim route and to starting a login. A login takes no `stats_version`. The analysis, track and stats routes take any version.

### Raising a version

1. When Coilbox's `main` raises `LOGGER_VERSION` or `RECORDER_VERSION`, raise `logger_version` or `recorder_version` by pull request. No runner is turned away by this.
2. After a newer runner is released, raise `min_logger_version` and `min_recorder_version` to its versions by pull request, if older runners should stop. Every runner below them gets `outdated` from then on, so do this only when its owners have a release to move to.
3. Raise `stats_version` when Coilbox's `main` raises `STATS_VERSION`. A runner more than one behind it gets `outdated`.

## Signing in from the terminal

The owner runs `coilbox-runner login`. The runner starts a login on the hub and prints a web address and a short code. The owner opens the address on any device, signs in, types the code, and approves the runner. The runner asks the hub every few seconds and receives its key once the owner approves.

1. The runner sends `POST /api/v1/runner/logins` with its name, platform and versions.
2. The hub answers with a device code, a user code, the page's address, how long the codes last and how often to ask.
3. The runner shows the address and the user code. It sends `POST /api/v1/runner/logins/token` with the device code every `interval` seconds.
4. The owner opens `/add-runner`. A signed out visitor is sent to sign in and then back to the page. They type the user code and see the runner's name, platform and versions, with Approve and Refuse.
5. On the runner's next request after approval, the hub makes a runner key labelled with the runner's name and returns it once.

The key is the same as one made on the account page. The account page lists it, and the owner can revoke it there.

### Starting a login

`POST /api/v1/runner/logins` with no `Authorization` header and a JSON body:

```json
{ "runner": "attic-1", "platform": "arm64-linux", "logger_version": 9, "recorder_version": 5 }
```

The four fields follow the rules they have on `POST /api/v1/runner/claims`. Other fields are ignored.

| Status | Body | What it means |
|---|---|---|
| `201` | `login` | The login is waiting for its owner. |
| `409` | `reason` `outdated`, with `logger_version` and `recorder_version` | The runner is out of date, by the rule in [Versions](#versions). The numbers are the hub's minimums, the versions the runner must update to. |
| `400` | `reason` `bad_request` | `error` says what is wrong with the body. |
| `429` | `reason` `too_many_requests` | Too many logins started from this address. `Retry-After` says how many seconds to wait. |

```json
{
  "login": {
    "device_code": "Zk3c0b7Jm1Qe9s2Lx8Vd4Tn6Ra5Wy0Hu7Gf3Pi1Bo",
    "user_code": "WDJB-MJHT",
    "verification_url": "https://hub.coilbox.org/add-runner",
    "expires_in": 900,
    "interval": 5
  }
}
```

| Field | What it is |
|---|---|
| `device_code` | A secret only the runner holds. It sends it to ask for the answer. The hub keeps only its hash. |
| `user_code` | What the owner types on the page. 8 letters from `BCDFGHJKLMNPQRSTVWXZ`, shown as two groups of four. |
| `verification_url` | The page the owner opens. It does not contain the code. |
| `expires_in` | How many seconds the two codes last. |
| `interval` | How many seconds the runner waits between asking. |

### Asking for the answer

`POST /api/v1/runner/logins/token` with no `Authorization` header and a JSON body:

```json
{ "device_code": "Zk3c0b7Jm1Qe9s2Lx8Vd4Tn6Ra5Wy0Hu7Gf3Pi1Bo" }
```

| Status | Body | What it means |
|---|---|---|
| `200` | `{"key": "cbrn_..."}` | The owner approved. The hub made the key for this answer, and the device code no longer works. |
| `202` | `{"state": "pending"}` | The owner has not answered. Ask again after `interval` seconds. |
| `403` | `reason` `denied` | The owner refused. Stop asking. |
| `404` | `reason` `expired` | There is no such login. The codes ran out, the key was already handed over, or the device code was never issued. Stop asking and start again. |
| `429` | `reason` `too_many_requests` | The runner asked sooner than `interval` after its last request. `Retry-After` says how many seconds to wait. |
| `400` | `reason` `bad_request` | `device_code` is missing or is not text. |

The hub never stores the key. It makes the key when it hands it over. Two requests with the same device code that arrive together get one key between them, and the other gets `404`.

### The page

`/add-runner` takes the code, ignoring case, spaces and the hyphen. A wrong code and a code that ran out get the same message. The page then shows "Add runner attic-1 to your account?" with the platform and versions, and tells the owner to approve only a runner they started themselves. A login is answered once. Only an active account can approve. One account can try 30 codes in five minutes.

### Limits

These are choices about how the sign in behaves, not measurements. They are set in `config/hub.php`, under `runners`.

- The codes last 900 seconds (`login_seconds`).
- The runner asks every 5 seconds (`login_interval`).
- One address can start 30 logins in five minutes (`login_starts`). That is the limit for starting a Coilbox sign in.
- One account can try 30 codes on the page in five minutes (`login_codes`). That is the limit for codes from an authenticator app.

The hub deletes logins that have run out every hour.

## What a runner is given

The hub gives the runner the first replay that matches the first need below. Within one need, the match that started most recently comes first. A replay has one need at a time, the lowest that applies.

| Order | `need` | When |
|---|---|---|
| 1 | `analysis` | The replay has no kept analysis. |
| 2 | `track` | The replay has an analysis and no track of the runner's `track_format` that is listed, being checked, or being uploaded under a reservation that has not run out. Offered only while a mirror takes tracks. |
| 3 | `newer_analysis` | The kept analysis has a logger version below the runner's, whatever the hub's wanted version. |
| 4 | `newer_track` | The listed track has a recorder version below the runner's, whatever the hub's wanted version, and a mirror reports that it replaces tracks. A track with no recorder version is never replaced. A replay is not offered while a replacement track is being checked, or is being uploaded under a reservation that has not run out. |
| 5 | `stats` | The replay has a kept analysis, a usable track and no match stats file. Offered only to a runner that sends `stats_version`. |
| 6 | `newer_stats` | The replay has a kept analysis and a usable track, and its stats file has a `stats_version` below the runner's. Offered only when the runner's stats version is the hub's or above. |

A usable track is the listed track of format 1 with a recorder version of at least `stats_recorder_version` (6) in `config/hub.php`, that no runner has reported as `track_unusable`. A runner makes a stats file from the kept log and the track, with no engine run. The kept log has no `unit_def` lines, so the runner reads each unit type's facts from the track's info chunk instead, and recorder 6 is the first to write them there (tomjn/coilbox#5634). A replay whose track is older is offered as `newer_track` first, which comes before the stats needs, so once a runner on recorder 6 replaces the track it can be offered as `stats`. Until a runner on recorder 6 replaces a replay's track, the replay is not offered as `stats`. A replay is also not offered for stats while a stats file sent for it is being checked.

For `analysis`, `track`, `newer_analysis` and `newer_track`, the runner does the same thing. It sends the log, waits for the hub's check, then sends the track. The analysis and track routes answer that the hub already has whichever one the replay did not need. Once both are kept, a runner that makes stats files sends the stats file too. For `stats` and `newer_stats`, it does what [Making a stats file](#making-a-stats-file) says.

The hub checks an analysis after it answers, so the runner waits. It sends the same log to `POST /api/v1/replays/{game_id}/analyses` again, and the hub answers `200` with the first send's `analysis`, in whatever state its check has reached. The runner repeats that until `analysis.state` is no longer `checking`. `kept`, `agreed` and `older` mean the hub accepted the analysis. `refused` means it did not, and `analysis.reason` says why. `replay-analyses.md` defines the states.

A replay is never offered when any of these is true:

- It is not listed.
- Another runner holds a claim on it that has not run out.
- The mirror that holds its file is off or unhealthy, so the hub has no link to give.
- The same account and runner name reported a failure for it at the same logger, recorder and stats versions. A failure reported by a runner that sent no stats version counts at every stats version.
- It does not pass the runner's restrictions.

## Claiming a replay

`POST /api/v1/runner/claims` with a JSON body:

```json
{
  "runner": "attic-1",
  "platform": "amd64-linux",
  "logger_version": 9,
  "recorder_version": 5,
  "track_format": 1,
  "games": { "only": ["Beyond All Reason"] },
  "engines": { "except": ["105.1.1-2511-g747f18b BAR105"] },
  "max_duration": 3600,
  "max_players": 8,
  "stats_version": 2
}
```

| Field | What it is |
|---|---|
| `runner` | A name the owner picks for the machine. Text of 1 to 100 characters, with no control characters. The hub keeps failures by account and runner name. |
| `platform` | One of `amd64-linux`, `amd64-windows`, `arm64-macos` or `arm64-linux`. The hub keeps it with a claim and a failure and does not filter by it. |
| `logger_version` | The runner's logger version. A whole number from 1 to 4294967295. |
| `recorder_version` | The runner's recorder version. A whole number from 1 to 4294967295. |
| `stats_version` | Optional. The version of the match stats files the runner makes, Coilbox's `STATS_VERSION`. A whole number from 1 to 4294967295. Leave it out, or send `null`, if the runner makes none. |
| `track_format` | The track format the runner makes. A whole number, at least 1. The hub takes track format 1 only, so a runner that sends another number is never offered `track` or `newer_track`. It is still offered analyses, by the version rule above. |

### Restrictions

All of these are optional, and a field sent as `null` counts as left out. A required field sent as `null` is refused. The runner keeps them in its own config and sends them with each claim. The hub stores none.

| Field | What it limits |
|---|---|
| `games.only` or `games.except` | A list of game names, compared with the replay's game exactly. Send one of the two, not both. |
| `engines.only` or `engines.except` | A list of engine versions, compared with the replay's engine exactly. Send one of the two, not both. |
| `max_duration` | The longest match, in whole game seconds. A whole number, at least 1. |
| `max_players` | The most seats, counting players and AIs but not spectators. A whole number, at least 1. A replay with no seat rows passes. |

Each list must hold at least one entry and at most 100. Each entry is text of 1 to 255 characters.

`max_duration` and `max_players` apply only to the needs that run the engine. A `stats` or `newer_stats` claim is made from the kept log and the listed track in seconds, so the hub offers it whatever the match's length and seats. The `games` and `engines` lists apply to every need.

### Answers

| Status | Body | What it means |
|---|---|---|
| `201` | `claim` | The replay is the runner's until `expires_at`. |
| `204` | None | Nothing for this runner now. `Retry-After` says how many seconds to wait. |
| `409` | `reason` `outdated`, with `logger_version` and `recorder_version`, and `stats_version` when the runner sent one | The runner is out of date, by the rule in [Versions](#versions). `logger_version` and `recorder_version` are the hub's minimums, and `stats_version` its current stats version. They are what the runner must update to. |
| `409` | `reason` `too_many_claims` | The account already holds the most replays it may, counting all its runner names. `Retry-After` says how many seconds to wait, as on a `204`. |
| `400` | `reason` `bad_request` | `error` says what is wrong with the body. |
| `401` | `error` | No key, or a key that does not work. |
| `429` | `reason` `too_many_requests` | The account sent 120 claim requests in a five minute window that starts at its first, counting all its keys and runner names and whatever the hub answered. `Retry-After` says how many seconds until it may ask again. |

Every refusal from these routes has the body `{"error": "<sentence>", "reason": "<code>"}`, except `401`, which has only `error`.

A `201` body is:

```json
{
  "claim": {
    "id": "0b6f6c2e-6d0a-4c43-9d55-2f9a7c1e8b10",
    "need": "analysis",
    "expires_at": 1794787560,
    "lease_seconds": 900,
    "replay": {
      "game_id": "9f2c4b1ad07e5386c1f4a92b6e8d0375",
      "url": "https://mirror.example/replays/9f2c4b1ad07e5386c1f4a92b6e8d0375.sdfz",
      "sha256": "77ab12c4...",
      "size": 684112,
      "engine": "2025.04.01",
      "game": "Beyond All Reason",
      "game_version": "test-28000-abc1234",
      "map": "Supreme Isthmus v1.8",
      "duration": 1830
    }
  }
}
```

| Field | What it is |
|---|---|
| `id` | The claim's id, a UUID. It is the `{id}` in the routes below. |
| `expires_at` | When the claim runs out, in whole Unix seconds. |
| `lease_seconds` | How long a claim lasts from when it is made or renewed. A whole number. |
| `need` | `analysis`, `track`, `newer_analysis`, `newer_track`, `stats` or `newer_stats`. |
| `replay` | The replay to run. Only the claim answer has it. A renew answer does not repeat it. |
| `replay.url` | Where to download the replay file. Check the file against `sha256` and `size`. |
| `replay.engine`, `replay.game`, `replay.game_version`, `replay.map`, `replay.duration` | Can be `null` for a replay whose summary named none. The other `replay` fields are never `null`. |
| `replay.duration` | How long the match lasted, in whole game seconds. For a replay a dedicated server or a Beyond All Reason autohost recorded, it ends at the first game over report, so it can be shorter than the header's length. |
| `track` | Only for `stats` and `newer_stats`. The listed track to make the stats file from. |
| `track.url` | Where to download the track. Check the file against `track.sha256` and `track.size`. Never `null`. |
| `log` | Only for `stats` and `newer_stats`. |
| `log.url` | The hub's address for the replay's kept log, as in [Fetching the kept log](#fetching-the-kept-log). |
| `log.logger_version` | The version of Coilbox's logger that wrote the kept log. Write it into the stats file as `loggerVersion`. It can be older than the runner's own `logger_version`, and the log's text does not hold it. |

A `stats` or `newer_stats` claim also has:

```json
{
  "claim": {
    "need": "stats",
    "track": {
      "url": "https://mirror.example/tracks/9f2c4b1ad07e5386c1f4a92b6e8d0375.cbtrack",
      "sha256": "5d41c09a...",
      "size": 2310455
    },
    "log": {
      "url": "https://hub.coilbox.org/api/v1/runner/claims/0b6f6c2e-6d0a-4c43-9d55-2f9a7c1e8b10/log",
      "logger_version": 8
    }
  }
}
```

All answers carry `Cache-Control: no-store` and the API's CORS headers. A `204` has no body.

## The lease

A claim lasts `lease_seconds` from when it is made or renewed. The hub's setting is 900 seconds. The runner renews every third of `lease_seconds`, which is every 300 seconds at that setting. It times this with its own timer. It does not compare its clock with `expires_at`, because a runner's clock can be wrong. If the runner stops, the claim runs out and the hub offers the replay to another runner.

An account can hold `open_claims` replays at once across all its runner names. The hub's setting is 4. When the hub has nothing to give, it tells the runner to wait `idle_seconds` in `Retry-After`. The hub's setting is 300 seconds. These three are choices about how the queue behaves, not measurements, and they are set in `config/hub.php`.

The claim route allows 120 claim requests in a five minute window for each account, whichever key or runner name sends them. That too is a choice. A runner that obeys `Retry-After` sends far fewer. Past the limit the hub answers `429`.

## Renewing a claim

`POST /api/v1/runner/claims/{id}/renew` with no body.

| Status | Body | What it means |
|---|---|---|
| `200` | `claim` with `id`, `need`, `expires_at` and `lease_seconds` | The claim now runs out `lease_seconds` from now. |
| `404` | `reason` `lapsed` | There is no such claim for this account. The claim ran out and is gone, or another runner has the replay, or the id is not the account's. Stop work on it. |
| `401` | `error` | No key, or a key that does not work. |

```json
{ "claim": { "id": "0b6f6c2e-6d0a-4c43-9d55-2f9a7c1e8b10", "need": "analysis", "expires_at": 1794788460, "lease_seconds": 900 } }
```

A renew answer has no `replay`. Keep the replay's details from the claim answer. The hub decides a renew from the claim alone, so work in progress carries on if the replay's mirror goes off or unhealthy.

A claim whose time has passed can still be renewed, as long as no other runner has taken the replay. Once another runner takes it, the old claim's `id` matches nothing.

## Fetching the kept log

`GET /api/v1/runner/claims/{id}/log` with the runner's key. The runner calls the `log.url` its claim gave.

| Status | Body | What it means |
|---|---|---|
| `200` | The log | The replay's kept `events.jsonl`, exactly as the hub keeps it, with `Content-Type: application/x-ndjson; charset=utf-8`. |
| `404` | `reason` `lapsed` | There is no such claim for this account. The runner holds no claim on the replay, the claim ended with `done` or `fail`, or another runner took it after it ran out. |
| `404` | `reason` `no_log` | The replay keeps no analysis. |
| `401` | `error` | No key, or a key that does not work. |

Any claim the account holds works, as for renew, but only a `stats` or `newer_stats` claim needs the log.

## Making a stats file

For a `stats` or `newer_stats` claim:

1. Fetch the log from `log.url`.
2. Download the track from `track.url` and check it against `track.sha256` and `track.size`. If it does not match, or the mirror does not answer, report `no_replay`.
3. Make the stats file from the two. If the track lacks what the file needs, such as the unit type facts in its info chunk, report `track_unusable`.
4. Send it to `POST /api/v1/replays/{game_id}/stats`, as [replay-stats.md](replay-stats.md) says, and send it again until `stats.state` is no longer `checking`.
5. Call `done` if the state is `kept` or `older`. Report `refused` with the hub's `reason` in `detail` if it is `refused`.

The runner downloads no replay file and runs no engine for these needs. Renew the claim as for any other need.

## Finishing a claim

`POST /api/v1/runner/claims/{id}/done` with no body. The runner calls it after it has sent everything the replay needed.

| Status | Body | What it means |
|---|---|---|
| `204` | None | The hub deleted the claim. |
| `404` | `reason` `lapsed` | There is no such claim for this account. |
| `401` | `error` | No key, or a key that does not work. |

A replay whose results passed has no need left at the runner's versions, so the hub does not offer it again.

## Reporting a failure

`POST /api/v1/runner/claims/{id}/fail` with a JSON body:

```json
{ "reason": "no_map", "detail": "Supreme Isthmus v1.8 is on none of the map sources." }
```

| Field | What it is |
|---|---|
| `reason` | One of the codes below. |
| `detail` | Optional text for whoever reads the hub's reports. The hub keeps the first 2000 characters and cuts the rest. A longer one is not refused. |

| `reason` | What happened |
|---|---|
| `no_replay` | The replay file could not be fetched, or was not the file the hub described. |
| `no_engine` | The runner could not get the replay's engine for its platform. |
| `no_game` | The runner could not get the replay's game. |
| `no_map` | The runner could not get the replay's map. |
| `diverged` | The run finished but did not reproduce the match, by Coilbox's own rules. |
| `timeout` | The engine did not finish in the time the runner allows. |
| `crashed` | The engine stopped before the end of the match. |
| `track_unusable` | Only for a `stats` or `newer_stats` claim. The claim's track lacks what the runner needs to make a stats file. The hub then hands that track out for stats to no runner, and offers the replay as `newer_track` to a runner on a newer recorder version. Once a new track is listed, it can be offered for stats again. |
| `refused` | The hub's check refused the analysis, the track or the stats file. `detail` holds the hub's reason. The runner calls `fail` with this reason and does not call `done`. If it called `done`, the hub would offer it the same replay again. |

| Status | Body | What it means |
|---|---|---|
| `204` | None | The hub kept the failure and deleted the claim. |
| `404` | `reason` `lapsed` | There is no such claim for this account. |
| `400` | `reason` `bad_request` | `reason` is not one of the codes above, `reason` is `track_unusable` on a claim that is not for stats, or `detail` is not text. The claim is still held. |
| `401` | `error` | No key, or a key that does not work. |

The hub then does not offer that replay to the same account and runner name at the same logger, recorder and stats versions. Another runner can still take it, and a runner that updates is offered it again.

## Sending the results

A runner sends its results with the same key to `POST /api/v1/replays/{game_id}/analyses` and `POST /api/v1/replays/{game_id}/tracks/uploads`. They are described in `replay-analyses.md` and `replay-uploads.md`. Once the hub keeps the analysis and lists the track, the runner sends the match stats file to `POST /api/v1/replays/{game_id}/stats`, described in [replay-stats.md](replay-stats.md). The hub's checks are the same as for a player's results.

## Calling from a browser

Every route answers `OPTIONS` with `204` and the API's CORS headers. The login routes send `Cache-Control: no-store`, as the claim routes do.
