# Sending a match stats file to the hub

This is how Coilbox and the replay runners send a replay's match stats file to the hub (#900). The file holds figures Coilbox works out once from an analysis and a track, such as what each team owned at every moment of the match. Its format is Coilbox's `docs/reference/match-stats-format.md`. The hub keeps the file whole and replay pages read from it.

Send a file only after the hub keeps the replay's analysis and lists its track, made from that analysis and a track of the same run.

## Sending one

`POST /api/v1/replays/{game_id}/stats` with the signed in user's bearer token and a JSON body. A runner key or an autohost key works in place of the token, as [replay-runners.md](replay-runners.md) says. The file then counts as sent by the key's account:

```json
{
  "stats_version": 1,
  "file": "H4sIAAAAAAAA..."
}
```

| Field | What it is |
|---|---|
| `game_id`, in the path | The game id of a replay the hub lists, as 32 lower case hex characters. |
| `stats_version` | The file's `statsVersion`. A whole number, at least 1. The check refuses a file whose `statsVersion` differs. |
| `file` | The file exactly as Coilbox wrote it, gzip and all, in standard base64 with padding (RFC 4648 section 4). Do not unpack it first. |

The hub has no limit of its own on the body. The web server refuses bodies over 5 MB (`deploy/nginx.conf`), and base64 makes the file a third larger, so a file over 3.75 MB is refused with `413` and that replay has no stats. The largest file Coilbox has measured is 65,440 bytes, at version 2. The check also refuses a file that unpacks to more than 32 MB of JSON.

### Answers

| Status | Body | What it means |
|---|---|---|
| `202` | `stats` | The hub will check it. |
| `200` | `stats` | The same person sent this file for this `stats_version` before. The answer is that first one, in whatever state its check left it. Nothing is checked again. |
| `409` | `reason: "no_analysis"` | The hub keeps no analysis for the replay. Send the analysis first. |
| `409` | `reason: "no_track"` | The hub lists no track for the replay. Send the track first. |
| `404` | `reason: "not_listed"` | The hub lists no replay with this game id. Send the replay first. |
| `400` | `reason: "bad_request"` | `error` says what is wrong, such as a `file` that is not base64. |
| `401` | | Not signed in. |

`stats` is:

```json
{ "id": 12, "game_id": "9cf5d76a4468b019403831ac99faf0f7", "stats_version": 1, "state": "checking", "reason": null }
```

To learn the result, send the same body again until `stats.state` is no longer `checking`, as a runner does for an analysis.

## The check

A queued job checks the file. It refuses one when:

| `reason` | What is wrong |
|---|---|
| `not_listed` | The replay stopped being listed before the check. |
| `no_analysis` | The replay no longer keeps an analysis. |
| `no_track` | The replay no longer lists a track. |
| `unreadable` | The file is not gzip, does not unpack, unpacks to more than 32 MB, is not one JSON object, or a header key or a part the hub knows has the wrong shape. `detail` says which. |
| `version_mismatch` | The file's `statsVersion` is not the `stats_version` sent. |
| `wrong_game` | The file's `gameId` is not the game id in the path. |
| `no_composition` | The file has no `composition`, so its counts cannot be checked. |
| `count_mismatch` | A team's counts differ from the kept analysis's, as below. |
| `check_failed` | The check did not finish after three tries. |

For each team on the kept analysis's `game_over` line, the number of `composition` rows with `why` 0 (started) must equal the log's `unit_created` lines for the team. The number of rows with `why` 2 (lost) or 5 (replaced) must equal all its `unit_destroyed` lines, including those for units listed in `game_over.dying`, because the file has a row for each of those too. Rows for other teams, such as Gaia, are not checked.

Nothing else in the file can be checked without the track. A file that was edited but kept the counts right would pass.

The hub reads the header keys, `unitTypes`, `composition` and `value`, which is what version 1 holds, `kills` and `teamUnitTypes`, which version 2 adds, and the `mobile` column on `unitTypes`, which version 3 adds. `mobile` is true for a unit type that moves and false for a building. When it is there, it must be a list of true or false as long as the table's other columns. A file before version 3 has no `mobile`, and the hub treats which types move as unknown. Version 4 adds `battles` and `battleRules` (#914). The hub reads `battles` with its `teams` and `types` tables. Every cell must be a whole number, except `wreckMetal`, which may be null. Each table's columns must be the same length, each `battle` must be a row of `battles`, and each `type` a row of `unitTypes`. `battleRules` is read only for `margin` and `presenceFrames`. Version 5 adds `advantage`, `keyMoments` and `advantageRules` (#915). The hub reads `advantageRules.step` and `stretch`. `advantage` must have a list of teams for each of its `sides`, and each of `army`, `economy` and, when there, `metalIncome` and `energyIncome` must have a list for each side, as many samples long as `advantageRules.step` gives, of whole numbers that add up to 10,000 at every sample. Every `keyMoments` cell must be a whole number, except `battle`, which may be null. Its columns must be the same length, each `side` must be one of `advantage.sides`, and each `battle` a row of `battles`. Version 6 adds `economy` and `economyRules` (#907). The hub reads `economyRules.builderStep`. Each of `factoryFrames`, `idleFactoryFrames`, `builderFrames` and `idleBuilderFrames` must have a whole number from 0 up for each of `economy.teams`, and so must the `metal` and `energy` lists of `stallFrames`, `excess` and `excessFrames`. Those three are absent together when the track had no team numbers. `idleBuilders` must have a list for each team, as many samples long as `builderStep` gives, of shares from 0 to 10,000 or null. Every `stretches` cell must be a whole number, except `unit` and `amount`, which may be null. Its columns must be the same length, each `team` must be one of `economy.teams`, each `kind` from 0 to 4, and each `end` after its `start`. A file with a newer `statsVersion` is checked the same way. Keys and parts the hub does not know are kept and served, and never refused.

## What the hub keeps

A replay keeps one file: the last that passed whose `stats_version` is at least the kept one's. Each file sent ends in one of these states:

| `state` | What happened |
|---|---|
| `kept` | It passed and is the replay's file. |
| `older` | It passed, but the replay keeps a file with a higher `stats_version`, or a file that passed later replaced it. |
| `refused` | It failed. `reason` says why. |

The file is kept in MariaDB as sent, still in gzip. It is deleted when a moderator removes the replay.

## Reading the kept file

`GET /api/v1/replays/{game_id}/stats/{sha256}` answers the kept file as JSON, where `sha256` is the SHA-256 of the gzip bytes, in lower case hex. A client that sends `Accept-Encoding: gzip` gets the stored bytes with `Content-Encoding: gzip`. The answer is cached for a year, because the file under one hash never changes. A hash that is not the kept file's answers `404` with `reason: "not_found"`, so a page reads the kept hash when it is drawn.

In the hub, read a kept file through `App\Domain\Replays\MatchStats`.

## The stats grid

The Summary tab of a replay's page has a grid of each team's figures at one time (#905). Coilbox's grid (tomjn/coilbox#5648) uses the same columns and rules, so the two agree. `App\Domain\Replays\MatchFigures` works them out on the server and `resources/js/replays/stats.ts` in the browser. A file with a `statsVersion` newer than `MatchStats::VERSION` still shows the grid, the side bars, the Armies tab, the Battles tab, the Units tab, the advantage chart and the economy block, drawn from the parts the hub knows (#929). Coilbox's format page says each version adds parts or columns and changes none of the older ones. A new part or column reaches a page only when a hub pull request reads it. Raise `hub.runners.stats_version` by pull request when the hub learns a new version, so runners still make files for the newer version.

The figures at frame `f` are:

| Column | What it is |
|---|---|
| Total value | The sum of `value.alive.metal` over every class, at the sample `floor((f - firstFrame) / step)` |
| Army value | The same over `offence` and `defence`: units built to fight, both moving and fixed |
| Economy value | The same over `economy` |
| Other value | The same over `factory`, `builder`, `intelligence`, `transport` and `unclassified`, and any class added later |
| Units | The sum of `built` over the team's `composition` rows at `f` or before. Units still being built are not counted |
| Units lost, value lost | The team's rows in `kills` at `f` or before, and the sum of their `metal`. Cancelled builds and self destructs count |
| Units killed, value killed | The rows in `kills` at `f` or before whose `killerTeam` is the team and whose `team` is another, and the sum of their `metal` |

Values are in metal, because the file keeps metal and energy apart and no rate between them is agreed. A version 1 file has no `kills`, so its losses and kills are shown as unknown.

The `minutes` query parameter chooses the time, counted from `firstFrame` as the unit map's clock counts. Without it the grid is at `lastFrame`. When the unit map plays, the grid follows its clock.

Each column is shaded against the other teams: the best team's cell has the strongest green, the worst none. For units lost and value lost, fewer is better.

The grid gives away who won once a side has no units left. Its reveal frame is the first frame at which every team on one side has no units, finished or being built, after having had some, or `lastFrame` when that never happens. At the reveal frame or later the grid stays hidden until the reader ticks "Show who won".

## The side bars

Below the grid, the Summary tab compares the sides at the same time (#910). Each row is one figure: each side's amount and a bar shared out between the sides by their part of the whole. A side's amount is the sum of its teams'. Teams with no side count together as "Unassigned". A row whose whole is 0 draws an empty bar. `App\Domain\Replays\SideBars` works the rows out on the server and `resources/js/replays/side-shares.ts` in the browser.

| Row | What it is |
|---|---|
| Total value, army value, value killed | The grid's figures |
| Metal produced a minute, energy produced a minute | From `replay_team.history`: the running total at the last sample at `f` or before, less the running total at the last sample a minute of match time before that, divided by the minutes between the two samples. 0 before the second sample |

The bars need the stats file, because they take its time, its `minutes` box and its reveal frame from the grid. Production is left out when any team has no history. Value killed is left out for a version 1 file. The page holds the history's two production series in the block's `data-history`, so the bars can follow the unit map's clock without another request.

## The Armies tab

The Armies tab of a replay's page shows what each player owned at one time (#906). It is offered whenever the replay keeps a stats file, of any `statsVersion`. `App\Domain\Replays\Armies` works it out on the server and `resources/js/replays/army-counts.ts` in the browser. It takes the `minutes` query parameter and follows the unit map's clock as the stats grid does, and it hides from the same reveal frame until the reader ticks "Show who won".

There is one block for each player, grouped by side. The block's bar splits the player's value in metal into the stats grid's army, economy and other values, and the player's `value.production.metal` at the same sample as its own segment.

Each unit type the player had at the chosen frame or before has a tile. Its counts at frame `f` are sums over the player's `composition` rows of that type at `f` or before:

| Count | What it is |
|---|---|
| Alive | The sum of `built` |
| Being built | The sum of `building` |
| Lost | The number of `lost` rows. A unit given away is not lost, and it leaves the giver's counts and joins the receiver's on the frame of the `given` and `received` rows |

Tiles are in this order:

1. The start unit.
2. The `factory` class.
3. The `economy` class.
4. The `defence` class.
5. Other buildings: types of every other class whose `mobile` is false, such as radar and construction turrets.
6. Units that move: types of every other class whose `mobile` is true.

Within each of those, tiles are by metal cost, cheapest first, then by name. The start unit is the type of the player's first `started` row, and any type the player started on the frame of one of its `replaced` rows. A file before version 3 does not say which unit types move, so every type of another class goes with the units that move, and buildings such as radar are sorted in among them. The browser keeps the order the server drew.

The page draws a tile for every unit type the player has at any time in the match, and hides those not yet had, so the clock only shows, hides and counts tiles and no build picture loads again.

## The Battles tab

The Battles tab of a replay's page lists the fights Coilbox found in the match (#914), from the file's `battles` part. It is offered whenever the replay keeps a stats file. A file before version 4, or one that names `battles` in `missing`, shows a line saying the replay has not been analysed for battles yet. `App\Domain\Replays\Battles` works the list out.

Each battle shows its time and how long it lasted, both counted from `firstFrame`. Its rows are the page's sides, each a sum over the teams of that side in the battle's `teams` table, so a side lists only the teams that were there. Teams on no side count together as "Unassigned". A row shows units lost, `lostMetal` as value lost, and `present` as units there. "Lost less" names the side with the least `lostMetal`. It is left out when only one side was there or two sides lost the same, and Unassigned is never in the running. For the last battle it hides until the reader ticks "Show who won". `wreckMetal` is shown only when it is not null.

Opening a battle shows a tile for each unit type each side had or lost there, from the `types` table, with its build picture: how many were there and how many were lost. Tiles are by most there, then most lost, then by name.

Each battle links to the tab with `minutes` at its start. With JavaScript, `resources/js/replays/battles.ts` asks the unit map to go to its first frame and zoom to its box, widened by `battleRules.margin` on every side. When the map plays, the same script draws a bar under the scrubber for each battle and outlines the box of each battle going on at the clock's frame. Battles that overlap in time take separate lanes of bars, by `resources/js/replays/battle-lanes.ts`. The box is in elmos, and the browser places it with the map size in the track's header.

## The advantage chart

The Economy tab of a replay's page has a chart of which side was ahead over the match (#915), from the file's `advantage` and `keyMoments` parts. `App\Domain\Replays\Advantage` works it out. The tab is offered when the replay keeps a stats file or a statistics history in `replay_team`. A replay with a file and no history shows only the chart, and one with history and no file only the history's charts. A file before version 5, or one with no `advantage`, shows a line saying the replay has not been analysed for advantage yet.

Each side's share is a band stacked on the bands of the sides before it, in the order of `advantage.sides`, so the bands fill the chart's height at every sample. A side is named "Team" and its ally team counted from 1, as on the Battles tab, and drawn in its first team's colour. The `advantage` query parameter chooses the share:

| `advantage` | Share of |
|---|---|
| `army`, or none | `army` |
| `economy` | `economy` |
| `metal` | `metalIncome` |
| `energy` | `energyIncome` |

A file made from a track with no team numbers has no income shares. Choosing one then shows a line saying so and draws no chart.

Each key moment is numbered in time order, marked on the chart at its `frame`, and listed below it with its side and `swing`. A moment with a `battle` links to that battle on the Battles tab, at `#battle-` and the battle's number. Any other links to the Economy tab with `minutes` at its time, and with JavaScript `resources/js/replays/battles.ts` moves the unit map there. The same script ticks the map's scrubber at each moment's `frame`.

A share chart shows who won at a glance, so the chart, its key moments and the scrubber's ticks hide for the whole match until the reader ticks "Show who won".

## Stalls, waste and idle factories

The Economy tab also has a block for each player (#907), from the file's `economy` part, below the advantage chart. `App\Domain\Replays\EconomyHealth` works it out. Players are grouped by side, in the page's order, then the teams on no side. A file before version 6, or one with no `economy`, shows no block. It shows no result, so it is not hidden with "Show who won".

Each player shows:

- time stalled on metal and on energy, from `stallFrames`
- metal and energy lost to full storage, from `excess`
- idle factory time, `idleFactoryFrames`, and its share of `factoryFrames`. Both add frames up over the player's factories, so two idle factories count twice. A player with no factory time shows "No factory"
- builders with no work, `idleBuilderFrames` as a share of `builderFrames`. This counts builders, not build power, and a builder the track recorded no work for counts as idle, which overstates it on older tracks. A player with no builder time shows "No builders"

When the file names `stallFrames`, `excess` and `excessFrames` in `missing`, those figures show "Not recorded".

Under the figures is a strip the length of the match, with a lane each for metal stalls, energy stalls and idle factories, and a bar for each stretch of those kinds. The stall lanes are left out when the stall figures are not recorded. Losses to full storage are not drawn, as they run for much of most matches. Each bar links to the Economy tab with `minutes` at its start, and with JavaScript `resources/js/replays/battles.ts` moves the unit map to its first frame, as it does for key moments.

The page shows the file's totals, not the stretches added up. Coilbox's format page says a team's stretches of each kind add up to its total. The frames do, but in Coilbox's two measured files a team's `excess` differs from its stretches' `amount` added up by up to 1, from rounding each stretch.

## The Units tab

The Units tab of a replay's page has a table of how each unit type of one team did over the whole match (#911). `App\Domain\Replays\UnitStats` works it out. It is offered whenever the replay keeps a stats file. A file with no `teamUnitTypes`, which is every version 1 file, shows a line saying so.

There is a row for each of the team's rows in `teamUnitTypes`, so a type the team built and did nothing with shows zeros. Each row has the type's build picture, its catalogue name linked to its page in the game's catalogue when the catalogue has it, and these columns:

| Column | What it is |
|---|---|
| Built, lost, kills, value killed | `built`, `lost`, `kills` and `killedMetal` |
| Value lost | The sum of `metal` over the team's rows of the type in `kills` |
| Damage dealt, damage taken | `damageDealt` and `damageTaken`. Left out when `loggerVersion` is before 5, because the logger wrote no `unit_damage` lines before then and the file has 0 |
| Killed for each metal | Value killed divided by `built` times the type's `metal` cost. A dash when none were built or the type has no metal cost |

Query parameters choose what the table shows, so it works without JavaScript:

| Parameter | What it does |
|---|---|
| `team` | The team. Without it, or for a team with no rows, the first of the page's teams that has rows |
| `sort` | The column: `name`, `built`, `lost`, `kills`, `killed`, `lostValue`, `dealt`, `taken` or `return`. Without it, `killed`. Names sort A to Z, the rest most first, with a type that has no figure last and ties by name |
| `unit` | A unit type's name. Its row opens what it killed and what killed it |

What it killed comes from the `matchups` rows with the team and type as attacker, added up by `targetType` over every other team. What killed it comes from the rows with them as the target, added up by the attacker's `type`. Both are by most value killed, then most kills. Damage is shown only when the file has `matchups.damage`. A file before version 7 has no matchups, so its rows cannot be opened. A row's kills and value killed equal its matchups added up, as Coilbox's format page says.

Lost units, such as a lost commander, give the result away, so the whole tab hides until the reader ticks "Show who won".

## Awards

From version 8 a file has an `awards` part (#956). It holds Coilbox's awards: the teams that destroyed, produced, took and waited the most. Each row is one place in one award, with columns `award`, `place`, `team` and `score`, and the part also has `unpriced`, the enemy units destroyed that have no metal cost. Coilbox's format page has the rules. `MatchStats::awards()` reads the part, and the hub keeps an award it does not know but does not show it.

The Summary tab shows the file's awards in place of the ones `AnalysisFacts` works out from the analysis, so the hub and Coilbox name the same winners. Awards the game recorded itself, as Beyond All Reason does, still win over both. A replay with no file, a file before version 8, or a file that names `awards` in `missing` shows the awards worked out from the analysis, as before. The page rounds each score, and the awards stay hidden until the reader ticks "Show who won".

## Scouting

From version 9 a file has a `scouting` part (#968). It says when each side first saw what its enemies had, from the sight a recorder 11 track holds. A side is an ally team. Its `types` table has a row for each side and each unit type an enemy had, with `seen`, the first frame in line of sight, and `radar`, the first frame on radar. Its `teams` table has a row for each side and each enemy team, with `startUnit` and `building`, the first frames the side had that team's start unit and any of its buildings in line of sight. A frame is null where the side never saw it. Coilbox's format page has the rules. `MatchStats::scouting()` reads the part.

The Summary tab's Scouting block, from `Scouting`, lists each side with when it first saw each enemy team's start unit and buildings, and each enemy unit type it detected or saw, earliest first. The engine sets the radar bit with every sight, so `radar` is never after `seen`. A type shows as detected only when `radar` is earlier, which means a radar unit found it first. Each time opens the page at its minute, and with JavaScript moves the unit map there, viewed as that side. A file before version 9, or one that names `scouting` in `missing`, shows no block. Scouting times do not give the result away, so the block does not hide with it.
