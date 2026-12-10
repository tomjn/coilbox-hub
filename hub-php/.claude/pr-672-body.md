Part of #672

Anyone can now download the shared replays as CSV files from `/replays/data`, linked from the replays list. A new set is written every Monday.

The page builds its column descriptions from the same list the files are written from, and a test checks each file's header against the page. That covers the acceptance check that the description matches the columns.

Parquet is not here, so this does not close the issue. Writing Parquet without a library means hand-writing the Thrift footer, and DuckDB is not installed on the machine this was built on, so the output could not be checked. Both PHP libraries need a new Composer package and `ext-bcmath`, which the droplet's PHP install list does not include:

- `flow-php/parquet` 0.48.0, MIT, released 17 November 2026
- `codename/parquet` v0.7.5, MIT, released 3 November 2026, also needs `ext-gmp`

The choices the issue left open:

- Three files, as the issue says: matches, players and build orders. Team totals and the analysis counts (buildings, units and other things finished, kills, losses) go on each player's row as `team_*` columns, rather than a fourth teams file. Players who share a team get the same team values, which the page says.
- An analysis counts only when its figures are in the current shape (`AnalysisFacts::VERSION`), as the replay page reads it. The awards, heat grids and per-unit figures are left out. They are nested lists that do not fit a flat file well.
- The hub keeps the newest 4 sets. That number is a choice, enough to repeat an analysis from the last month.
- `/replays/data/latest/<file>.csv` always gives the newest set, so a DuckDB script can read the URL directly.
- Names are written as players typed them. A name starting with `=` could run as a formula in a spreadsheet. Prefixing it would change the data for everyone loading it into a database, so the page warns about it instead.

Run against the local `hub` MariaDB, the export wrote 2 matches, 18 players and 6,970 build orders. Python's `csv` module read every row with the header's column count. DuckDB was not available to open the files.

![The replay data page with the latest files and the column tables](/var/folders/dw/wdtnsdn154db04ymxv90t9tm0000gn/T/shots/replay-data.png)

## After merging

1. Install the cron entry, as `deploy/README.md` says under "Scheduled commands". The deploy does not copy files outside the release.
2. Optionally write the first set now, without waiting for Monday: `sudo -u www-data php artisan replays:data` in `/srv/www/hub.coilbox.org/current`.
