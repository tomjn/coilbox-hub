# Usage telemetry design

## Goal

Answer "how many people used Coilbox today and this week, and on which versions", and show those figures over time beside the download counts the hub already keeps. Moderators see this on `/ops`.

The hub stores counts only. It never stores an IP, a hashed identifier, or a row per report. Nothing it keeps can be tied back to a person.

## What the owner asked for

- Count users and their versions, for example "12 users in the last week on these versions".
- Show the figures over time.
- No IPs saved, no hashed identifiers for de-duplication.
- Someone who upgrades can count as a second person.
- Show downloads over time on the same page, using only data the hub already collects. No new download tracking.

## How counting works without identifiers

The Coilbox app does the de-duplication. It reports at most once a day, and marks the first report of each week. The hub adds 1 to a counter for the day, and to a counter for the week when the report is marked.

The hub cannot build weekly counts from daily ones, because one person reporting on seven days would count as seven. So the app tells the hub which report is the first of the week.

A new version resets the app's record of when it last reported, so an upgrade sends a fresh daily and weekly report for the new version. This counts the person twice in that week, which the owner accepts.

## Data

A new MariaDB migration, named after the latest existing one in `hub-php/database/migrations`, creates `app_usage`:

| Column | Type | Notes |
|---|---|---|
| `period` | string, 4 | `day` or `week` |
| `period_start` | date | The UTC day, or the Monday of the ISO week |
| `version` | string, 20 | For example `1.35.0` |
| `count` | unsigned int | Reports received |

The primary key is (`period`, `period_start`, `version`). There is no model, matching `download_day`. Rows are kept for good, as they hold only counts.

Each report runs an upsert that adds 1, in the same way as `Downloads::record` in `hub-php/app/Domain/Downloads/Downloads.php`. The upsert must work on SQLite and MariaDB, as tests run on both.

## API

`POST /api/v1/usage`, in a new `hub-php/routes/api/usage.php`. No sign in.

Request body:

```json
{ "version": "1.35.0", "first_this_week": true }
```

- `version` is required and must match `^\d+\.\d+\.\d+$`. Anything else gets `422`. This keeps junk strings out of the table.
- `first_this_week` is an optional boolean that defaults to false.
- The hub adds 1 to today's `day` row, using the UTC date. If `first_this_week` is true it also adds 1 to the current ISO week's `week` row.
- A success returns `204` with no body.
- Errors use the existing `Api::error` shape.

Rate limiting uses a new named limiter in `AppServiceProvider`, keyed on the request IP in the cache, like the other limiters there. The IP is never written to the database or logged by this code. The limit is 30 reports per 5 minutes per address, the same as the `auth-authorize` limiter. The owner chose it. An honest install sends one or two reports a day, so only a crowd behind one address, like a LAN party, would come near it.

A failure to write the counter is logged without the IP and still returns `204`, as with download counting. A lost report doesn't matter to the app.

## What the Coilbox app has to do

This is the contract for a separate change in the Coilbox repo. It is not built as part of the hub work.

1. Store the date and ISO week of the last report, and the version it was sent for.
2. On start, and once a day while running, send a report if no report has been sent today for this version.
3. Set `first_this_week` when no report has been sent this ISO week for this version.
4. Treat a version change as no report sent yet.
5. Add a setting, on by default, that stops reports. Next to it, say exactly what is sent: the app version and whether this is the first report this week.
6. Send nothing from dev builds, which report version `0.0.0`.
7. Ignore any failure to send. Don't retry within the same day.

The app's day and week use local time and the hub's use UTC, so a report near midnight can land on the next or previous day. That's acceptable for these figures.

## The page

A "Usage" section on `/ops` (`hub-php/app/Http/Controllers/Moderation/OpsController.php` and `hub-php/resources/views/moderation/ops.blade.php`), behind the existing `is_moderator()` check.

1. Headline figures: users today and users this week, each split by version.
2. Weekly users, last 26 weeks, one line per version.
3. Daily users, last 30 days, one line per version.
4. Daily downloads, last 30 days, one line per kind with downloads in the window (`game`, `map`, `item`), read from `download_day`.
5. Weekly downloads, last 26 weeks, the same daily rows added up by ISO week.

In the version charts, the five versions with the most users in the window get their own line, and the rest are added together as "other". Adding downloads up into weeks is correct, because downloads are counted events and not people.

Download counts have the meaning they already have: one per network, per item, per day (see `Downloads::record`). A chart starts no earlier than the first day `download_day` has data. After that, a day with no downloads shows as zero.

Charts are server-rendered SVG, copying `hub-php/resources/views/components/replays/chart.blade.php`. No chart library.

The reads are not cached. Only moderators load the page, and the tables are small: at most one row per version per day.

## Privacy page

`hub-php/resources/views/auth/privacy.blade.php` says the hub has "no analytics". That stops being true, so the page drops those words and gains a line saying what the report sends, what the hub keeps, that the report says whether it is the app's first of the week, and that Coilbox's settings turn it off.

## Tests

PHPUnit tests that pass on SQLite and MariaDB:

1. A report adds 1 to today's `day` row for its version.
2. A report with `first_this_week` also adds 1 to this week's `week` row.
3. Two reports for the same version on the same day give a count of 2.
4. A missing or malformed version gets `422` and writes nothing.
5. Going over the rate limit gets `429`.
6. After a report, no table holds the request's IP.
7. The usage read returns the five versions with most users and an "other" total.
8. Weekly downloads equal the sum of their days.
9. Someone who isn't a moderator gets refused at `/ops`.

## Out of scope

- Operating system, locale, or anything beyond the version.
- Downloads split by Coilbox version.
- A public page.
- Backfilling. There is no past usage data to fill from.
- The Coilbox app change, which is tomjn/coilbox#5606.
