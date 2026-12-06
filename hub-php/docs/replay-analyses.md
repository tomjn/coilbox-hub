# Sending a replay analysis to the hub

This is how Coilbox sends the result of an analysis run to the hub (#664). An analysis run plays a replay back in the engine under Coilbox's replay logger. The hub cannot run one, so players send theirs.

Send one only for a run Coilbox found reproduced the match, with no disagreements. The hub checks it against the replay with the same rules and refuses one that differs.

## Sending one

`POST /api/v1/replays/{game_id}/analyses` with the signed in user's bearer token and a JSON body. A runner key or an autohost key works in place of the token, as [replay-runners.md](replay-runners.md) says. The analysis then counts as sent by the key's account:

```json
{
  "logger_version": 7,
  "events": "{\"kind\":\"header\",\"format\":1,...}\n{\"kind\":\"game_start\",\"frame\":0}\n..."
}
```

| Field | What it is |
|---|---|
| `game_id`, in the path | The game id of a replay the hub lists, as 32 lower case hex characters. |
| `logger_version` | Coilbox's `LOGGER_VERSION` for the logger that made the run, in `demo/analysis/log.rs`. A whole number, at least 1. The log does not hold it. |
| `events` | The run's `events.jsonl` as the logger wrote it, as one string. Send only the logger's lines. Coilbox's own first line in its stored copy, `"kind":"analysis"`, is not part of it. |

The final totals are not sent apart from the log. They are the log's `game_over` line.

### Resource transfers

A log from `logger_version` 9 or later has one `resource_transfer` line for each share of metal or energy one team asked the engine to give another:

```json
{"kind":"resource_transfer","frame":1110,"team":0,"from":1,"resource":"metal","amount":25.5}
```

| Field | What it is |
|---|---|
| `frame` | The game frame when the share was asked for. |
| `team` | The team that received it. |
| `from` | The team that gave it. |
| `resource` | `"metal"` or `"energy"`. |
| `amount` | How much, to a tenth. |

The engine's own sharing of overflow among allies has no line, because it is passive and not a gift. A gift that cannot be paired with its receiver, because two teams sent the same resource in one frame, has no line either. The hub does not check these lines against the team totals, so the check accepts a log with or without them. The `unit_given` lines are separate and unchanged.

The hub marks a milestone time as helped when an ally gave the team a unit or resources at or before that time. For a log from version 9 or later it reads the first `unit_given` line and the first `resource_transfer` line from an ally team. A transfer line with an unknown resource, no amount above nothing, or a giver who is the receiver or on another ally team is ignored. A log from an earlier version has no transfer lines, so the hub reads the replay's statistics history instead, which can mark a time as helped up to 15 seconds early.

### Damage by unit type

A log from `logger_version` 10 or later has one `unit_type_damage` line, written at game over just before the last damage lines and the `game_over` line (tomjn/coilbox#5629):

```json
{"kind":"unit_type_damage","frame":17117,"pairs":[0,13,1,8,130,0,0,13,1,9,735,1]}
```

`pairs` is a flat list of six numbers for each pair of unit types that did any damage or made any kill: the attacker's team and unit def id, the victim's team and unit def id, the damage dealt and the number of kills. The hub keeps the line with the log. It is not a unit line, so the check does not count it, and the check accepts a log with or without it. On a 9.5 minute match it made the log 1,238 bytes longer, 159,683 bytes before and 160,921 after.

Anybody signed in can send an analysis for any listed replay, not only the person who sent the replay. The hub has no limit of its own on the body. The web server refuses bodies over 5 MB (`deploy/nginx.conf`). The logs Coilbox has measured were 3 KB to 181 KB.

### Answers

| Status | Body | What it means |
|---|---|---|
| `202` | `analysis` | The hub will check it. |
| `200` | `analysis` | The same person sent this log for this logger version before. The answer is that first one, in whatever state its check left it. Nothing is checked again. |
| `404` | `reason: "not_listed"` | The hub lists no replay with this game id. Send the replay first. |
| `400` | `reason: "bad_request"` | `error` says what is wrong. |
| `401` | | Not signed in. |

`analysis` is:

```json
{ "id": 12, "game_id": "9cf5d76a4468b019403831ac99faf0f7", "logger_version": 7, "state": "checking", "reason": null }
```

## The check

A queued job checks the analysis. It refuses one when:

| `reason` | What differs |
|---|---|
| `not_listed` | The replay stopped being listed before the check. |
| `unreadable` | A line is not a JSON object with a `kind`. |
| `no_header` | There is no `header` line. |
| `unknown_format` | The header's `format` is not 1. |
| `wrong_map` | The header's `map` is not the replay's map. |
| `no_game_over` | There is no `game_over` line. |
| `outcome_mismatch` | The winners, in any order, the game seconds (the game over frame divided by 30, rounded down), or the number of teams differ from the replay's. |
| `no_totals` | The replay has no final totals for a team. |
| `total_mismatch` | A team's `samples` or any of its 19 totals differ from the replay's end of game block. Fractions are compared as 32 bit floats. |
| `count_mismatch` | A team's lines differ from its unit counts. There must be one `unit_created` line per unit produced and one `unit_destroyed` line per unit died, leaving out the last death line of each unit listed in `game_over.dying`. There must also be one `unit_given` line per unit received or sent, and one with `captured` true per unit captured or captured from the team. A gift counts for its `team` and its `from`. |
| `check_failed` | The check did not finish after three tries. |

These are the rules Coilbox applies in `demo/analysis/divergence.rs`, except the count of desync warnings, which is in the engine's output and not the log.

### A replay a dedicated server recorded

Zero-K's replays, and any other game's that a dedicated server records, hold no team totals (#960). The hub tells such a replay apart when the file is listed: its end of game block counts the teams and holds no statistics samples for any of them. The header's length is then the server's last frame, not the game over, and its team count can leave out a team.

An analysis of such a replay is checked on the header, the map, the game over line and the winners as above. In place of the game seconds, the team count, the totals and the unit counts, the log's game over `frame` must be no later than the first game over report in the replay's packet stream. A player's game sends that report once it has simulated the game over, so the real one cannot be later. A run that ends after it is refused with `outcome_mismatch`.

A server writes its end of game block even for a match quit part way. A replay with no game over report is not listed, so it never gets an analysis.

The hub keeps such an analysis as only partly checked, and the replay's page says so. Tracks and match stats files are taken for it as for any other kept analysis. Coilbox sends it the same way, with nothing added. Coilbox applies the same rule, `RecordedOutcome::NoTotals` in `analysis/divergence.rs`.

Positions, kills and damage cannot be checked this way. A log that was edited but kept the totals right would pass.

### A replay a Beyond All Reason autohost recorded

Most Beyond All Reason matches are hosted by an autohost, and its replays hold one statistics sample per team (#964). No engine writes that. A server writes none, and a player's engine writes a sample every statistics period, the first at frame 0. The one sample is the team's final totals, labelled with the frame its next sample was due. For a game over at frame 26353, with samples 450 frames apart, the sample is labelled 26550, which is 59 periods, so a run has 60 samples. The header's length is the server's last frame, as for a server's replay.

The hub tells such a replay apart when the file is listed: every team in its end of game block has exactly one sample, and the statistics period in the header is more than 0. It keeps the first game over report's frame, as for a server's replay. Each team's `samples` is the count the sample's frame implies, the frame divided by the period in frames, plus 1.

An analysis of such a replay is checked as a player's replay is, with two changes. In place of the game seconds, the log's game over `frame` must be no later than the first game over report, and a run that ends after it is refused with `outcome_mismatch`. Each team's `samples` must be the count the sample's frame implies, so a run that ended in another statistics period is refused with `total_mismatch`. The team count, every total and the unit counts are checked against the sample as usual.

The hub keeps such an analysis as fully checked. Coilbox applies the same rule, `RecordedOutcome::FinalTotals` in `analysis/divergence.rs` (tomjn/coilbox#5719).

## What the hub keeps

A replay keeps one analysis: the first that passed from the newest logger version sent. Each one sent ends in one of these states:

| `state` | What happened |
|---|---|
| `kept` | It passed and is the replay's analysis. |
| `agreed` | It passed for the logger version the replay keeps, after another. |
| `older` | It passed, but the replay keeps an analysis from a newer logger version, now or since. |
| `refused` | It failed. `reason` says why. |

The agreement count is the number of different people whose analysis passed for the kept logger version, the kept one's sender included. The same person sending twice counts once, because the count is there to show how many separate runs matched. A newer logger version that passes replaces the kept analysis and starts its own count.
