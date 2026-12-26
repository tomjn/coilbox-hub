# Running the hub on the droplet

The hub lives at `/srv/www/hub.coilbox.org`. GitHub Actions builds each release, copies it to `releases/<commit>`, then `deploy/release.sh` switches `current` to it. The droplet needs PHP but not Node or bun.

```
/srv/www/hub.coilbox.org/
  current -> releases/<commit>
  releases/
  shared/.env
  shared/storage/
```

## One time setup

1. Point `hub.coilbox.org` at the droplet with an A record, and an AAAA record if it has IPv6.
2. Install PHP, the extensions the hub uses, and the memcached server that holds its cache. Sessions are kept in MariaDB, so a full cache never signs anyone out:

   ```
   sudo apt install php8.4-fpm php8.4-cli php8.4-curl php8.4-mbstring php8.4-xml php8.4-intl php8.4-zip php8.4-gd php8.4-mysql php8.4-memcached memcached
   sudo systemctl enable --now memcached
   ```

3. Create the folders. They belong to the deploy user and the `www-data` group PHP-FPM runs as, and the deploy user must be in that group. The setgid bit keeps new files in `www-data`, and the release script makes them group writable:

   ```
   sudo usermod -aG www-data "$USER"
   sudo mkdir -p /srv/www/hub.coilbox.org/releases /srv/www/hub.coilbox.org/shared/storage
   sudo chown -R "$USER":www-data /srv/www/hub.coilbox.org
   sudo chmod 2775 /srv/www/hub.coilbox.org/shared /srv/www/hub.coilbox.org/shared/storage
   ```

4. Write `shared/.env`. Start from `deploy/env.example` and set:

   ```
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://hub.coilbox.org
   APP_KEY=            # php artisan key:generate --show, on any machine
   CACHE_STORE=memcached
   SESSION_DRIVER=database
   SESSION_LIFETIME=43200
   SESSION_SECURE_COOKIE=true
   ```

   Keep the file readable only by the deploy user and PHP.

5. Create the hub's MariaDB database and user. MariaDB 11.8 already runs on the droplet, listening on `127.0.0.1` only. This makes a random password and writes it straight into `shared/.env`, so it never appears on screen:

   ```
   ENV=/srv/www/hub.coilbox.org/shared/.env
   PASS=$(openssl rand -hex 32)
   sudo mariadb <<SQL
   CREATE DATABASE hub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'hub'@'localhost' IDENTIFIED BY '$PASS';
   GRANT ALL PRIVILEGES ON hub.* TO 'hub'@'localhost';
   SQL
   printf 'DB_CONNECTION=mariadb\nDB_SOCKET=/run/mysqld/mysqld.sock\nDB_DATABASE=hub\nDB_USERNAME=hub\nDB_PASSWORD=%s\n' "$PASS" >> "$ENV"
   unset PASS
   ```

   The droplet's MariaDB has `skip_name_resolve` on, so `'hub'@'localhost'` only matches connections over the socket. A connection to `127.0.0.1` is refused, which is why `shared/.env` sets `DB_SOCKET` and no `DB_HOST`. Each release runs `php artisan migrate --force` before it goes live.

6. Let the deploy user reload PHP-FPM and nothing else, so a release can clear OPcache. Run `sudo visudo -f /etc/sudoers.d/hub-deploy` and add, with your deploy user's name:

   ```
   deployuser ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm
   ```

7. Get a certificate, then install the Nginx site. On this droplet one Nginx site, `/etc/nginx/sites-available/http`, answers port 80 for every host. It sends each request to the same address on HTTPS, except certbot's checks, which it answers from `/var/www/html`. So certbot proves the domain through that folder, and the hub needs no port 80 setup of its own:

   ```
   sudo certbot certonly --webroot -w /var/www/html -d hub.coilbox.org
   sudo cp deploy/nginx.conf /etc/nginx/sites-available/hub.coilbox.org
   sudo ln -s /etc/nginx/sites-available/hub.coilbox.org /etc/nginx/sites-enabled/hub.coilbox.org
   sudo nginx -t && sudo systemctl reload nginx
   ```

   Nginx keeps serving the certificate it loaded until it reloads, so have certbot reload it after each renewal:

   ```
   printf '#!/bin/sh\nsystemctl reload nginx\n' | sudo tee /etc/letsencrypt/renewal-hooks/deploy/reload-nginx
   sudo chmod 755 /etc/letsencrypt/renewal-hooks/deploy/reload-nginx
   ```

8. Make an SSH key for GitHub Actions to deploy with, used for nothing else. Put the public half in the deploy user's `~/.ssh/authorized_keys`. Then add these secrets to the hub repository's `production` environment:

   - `DEPLOY_HOST`: the droplet's address.
   - `DEPLOY_USER`: the deploy user.
   - `DEPLOY_SSH_KEY`: the private key.
   - `DEPLOY_KNOWN_HOSTS`: the output of `ssh-keyscan <droplet address>`.

9. In each sign in provider's developer settings, register `https://hub.coilbox.org/auth/<provider>/callback` as the OAuth app's callback, with `<provider>` one of `discord`, `github`, `google` or `twitch`. Put each app's client id and secret in the droplet's `.env`, as `deploy/env.example` shows.

10. After the first deploy, install the queue worker. See [Queue worker](#queue-worker).

## Deploying

A push to `main` that changes `hub-php/` deploys. The Actions tab can also run the "Deploy the PHP hub" workflow by hand.

To roll back, point `current` at an older release, reload PHP-FPM and restart the queue worker:

```
ln -sfn /srv/www/hub.coilbox.org/releases/<older commit> /srv/www/hub.coilbox.org/current
sudo systemctl reload php8.4-fpm
php /srv/www/hub.coilbox.org/current/artisan queue:restart
```

Rolling back past the release that dropped `data_move` (#603) needs that table back, because older releases read it on every request and answer 503 without it. Run `php artisan migrate:rollback --step=1` in the newer release first, while it is still current, if the drop was the last migration to run. It puts the table back with every area set to `mariadb`.

Never roll back to a release older than #597. The game catalogue moved to MariaDB then, and Supabase's copies of it are gone.

Rolling back past the release that kept decided mirror requests (#761) makes `/moderation/mirrors` list approved and rejected requests as waiting, and its Approve button would add a rejected mirror. The older release does not know the `state` column. Before rolling back, run `DELETE FROM mirror_request WHERE state <> 'waiting'` in MariaDB, which drops the kept history.

## Queue worker

Work that should not keep a request waiting is queued in the `jobs` table. `deploy/hub-queue.service` runs `php artisan queue:work` under systemd as `www-data` to do it. systemd starts it at boot and starts it again whenever it stops. Each deploy runs `php artisan queue:restart`, which makes the worker finish its current job and exit, so the new one runs the new release.

The worker reads `.env` through the cached config when it starts. After running `php artisan config:cache` by hand, also run `php artisan queue:restart`.

### Install the worker

Do this once, after the release that contains `deploy/hub-queue.service` has deployed.

1. Check `grep QUEUE /srv/www/hub.coilbox.org/shared/.env` prints nothing, or only `QUEUE_CONNECTION=database`.
2. Copy the unit: `sudo cp /srv/www/hub.coilbox.org/current/deploy/hub-queue.service /etc/systemd/system/`
3. Load it: `sudo systemctl daemon-reload`
4. Start it now and at every boot: `sudo systemctl enable --now hub-queue`
5. Check `systemctl status hub-queue` says `active (running)`.

A deploy does not copy the unit. After a change to `deploy/hub-queue.service`, repeat steps 2 and 3, then run `sudo systemctl restart hub-queue`.

### Check it runs jobs

In `/srv/www/hub.coilbox.org/current`:

1. `php artisan jobs:test` queues a test job.
2. Within a minute, `grep "Queue test job ran" storage/logs/queue-test.log` shows a new line. It gives the seconds the job waited, the release the worker runs and the memory it used.

If no line appears, `sudo journalctl -u hub-queue -n 50` shows what the worker did.

To check it comes back after a restart, run `sudo reboot`, then repeat both steps. To check it picks up a deploy, run the "Deploy the PHP hub" workflow, then repeat both steps. The `release` in the new line is the new release folder.

### Failed jobs

A job that throws, or takes longer than 60 seconds, is not tried again. It is kept in the `failed_jobs` table. A job that ends the worker by running out of memory ends up there too, once the worker picks it up again 90 seconds or more after it started. In `/srv/www/hub.coilbox.org/current`:

1. `php artisan queue:failed` lists them with their ids.
2. `sudo journalctl -u hub-queue` and `storage/logs/laravel-<date>.log` say why. So does the `exception` column of `failed_jobs`.
3. `php artisan queue:retry <id>` queues one again. `php artisan queue:retry all` queues all of them.
4. `php artisan queue:forget <id>` removes one. `php artisan queue:flush` removes all of them.

### Memory limits

Measured on 26 November 2026 with `queue:work` running `jobs:test --replay` three times on a 4.8 MB replay of a 52 minute, 16 player Beyond All Reason match, on macOS with PHP 8.3 and MariaDB 11.8:

| Measure | Result | Source |
| --- | --- | --- |
| Most PHP held during a job | 63.2 MB | `peak_memory_mb` in the log line |
| PHP held between jobs | 32 MB | `memory_before_mb` in the log line |
| Most the whole process held | 83 MB (87,212,032 bytes) | `maximum resident set size` from `/usr/bin/time -l` |

The limits in the unit leave room above those figures. The margins are a choice, not a measurement.

| Limit | Value | What happens past it |
| --- | --- | --- |
| `--memory` | 64 MB, twice what PHP held between jobs | The worker exits after the job and systemd starts a new one |
| `memory_limit` | 256 MB, about four times the most PHP held | PHP ends the job and the worker, and systemd starts a new one |
| `MemoryMax` | 384 MB, room for `memory_limit` and the rest of the process | Linux ends the worker, and systemd starts a new one |

The droplet has 2 GB of RAM and had 43% in use on 26 November 2026, so a worker at `MemoryMax` still fits.

To measure on the droplet, in `/srv/www/hub.coilbox.org/current`:

1. Copy a long match's replay to `/tmp` on the droplet, and check `www-data` can read it with `chmod 644`.
2. `sudo systemctl restart hub-queue`, so earlier jobs are not counted.
3. Run `php artisan jobs:test --replay=/tmp/<name>.sdfz` twice. The second line's `memory_before_mb` is what a job leaves behind.
4. `grep "Queue test job ran" storage/logs/queue-test.log` gives the PHP figures.
5. `systemctl status hub-queue` and `cat /sys/fs/cgroup/system.slice/hub-queue.service/memory.peak` give the memory the whole process used, the second as the peak in bytes.

## Scheduled commands

Laravel's scheduler, in `routes/console.php`, runs commands at set times. `deploy/hub-schedule.cron` runs `php artisan schedule:run` once a minute as `www-data`, and the scheduler starts whatever is due. Today that is `widgets:fetch` and `skins:fetch` every day at 03:00 UTC and `replays:data` every Monday at 04:00 UTC. None of them runs until the cron entry below is installed.

### Install the cron entry

Do this once, after the release that contains `deploy/hub-schedule.cron` has deployed.

1. Copy it: `sudo cp /srv/www/hub.coilbox.org/current/deploy/hub-schedule.cron /etc/cron.d/hub-schedule`
2. Make it owned by root and not group writable, or cron ignores it: `sudo chown root:root /etc/cron.d/hub-schedule && sudo chmod 644 /etc/cron.d/hub-schedule`
3. In `/srv/www/hub.coilbox.org/current`, `php artisan schedule:list` shows `widgets:fetch`, `skins:fetch` and `replays:data` and when each next runs.

A deploy does not copy the file. After a change to `deploy/hub-schedule.cron`, repeat steps 1 and 2. A change to the schedule in `routes/console.php` needs nothing, because each run reads `current`.

### Widget listings

`widgets:fetch` fetches every listed widget's source address again, so a listing shows a changed file, follows a moved address and says when the source cannot be reached. To fetch them now, without waiting for 03:00:

1. `sudo -u www-data php artisan widgets:fetch --dry-run` says how many widgets it would fetch.
2. `sudo -u www-data php artisan widgets:fetch` fetches them. It prints each one it could not read, and why.

### Skin listings

`skins:fetch` reads the `skin.json` of every listed skin's latest release again, so a listing shows a new release's name and description and records when the file cannot be read. To fetch them now, without waiting for 03:00:

1. `sudo -u www-data php artisan skins:fetch --dry-run` says how many skins it would fetch.
2. `sudo -u www-data php artisan skins:fetch` fetches them. It prints each one it could not read, and why.

### Replay data files

`replays:data` writes three CSV files of the listed replays into `shared/storage/app/replay-data/<date>/`, and keeps the newest four sets. To write a set now, without waiting for Monday, run it as `www-data` so the hub can replace the files later:

1. `sudo -u www-data php artisan replays:data --dry-run` says how many replays it would write.
2. `sudo -u www-data php artisan replays:data` writes them, and prints each file's rows.
3. `/replays/data` links the new set.

If no set appears on a Monday, `journalctl -u cron --since today | grep schedule:run` shows whether cron ran the scheduler, and `storage/logs/laravel-<date>.log` shows any error.

## Players from replays listed before #792

The hub works out a player from each listed replay as it is listed. Replays listed before that need one run of `replays:players`, in `/srv/www/hub.coilbox.org/current`, once the release with it is live:

1. `sudo -u www-data php artisan replays:players --dry-run` lists the replays it would count and writes nothing.
2. `sudo -u www-data php artisan replays:players` counts them and prints how many players there are.

Only replays sent with a lobby address on a server in the moderation page's "Lobby servers" list make players, and only for seats with an account number. Replays checked before #789 have no account numbers, so they make none. Running it again counts the same players. A moderator adding, editing or removing a lobby server updates the players by itself, with no need to run this again.

3. On the moderation page's "Lobby servers" list, give each server an address name. Player pages need it for their addresses.

Run both commands once more after the release with player pages (#793) is live, even if you ran them before. This run records when each player's figures were last worked out, and a player page shows no date until it has been recorded.

### Account numbers for replays checked before #789 (#831)

Replays checked before #789 have no account numbers, so `replays:players` makes no players from them. `replays:account-numbers` reads each such replay's file again from its mirror, fills in the missing account numbers, then works out the replay's players. Run it in `/srv/www/hub.coilbox.org/current` once the release with it is live:

1. `sudo -u www-data php artisan replays:account-numbers --dry-run` lists the listed replays it would read and writes nothing.
2. `sudo -u www-data php artisan replays:account-numbers` reads them and says how many account numbers each file gave.

It reads only listed replays that have a seat with no account number. A replay whose file has none (a game that does not write them) is read again on each run and changes nothing. A replay that gets numbers still makes no players until it has a lobby server, which a sender gives by sending the replay again (#832). The hub works out its players by itself when that sender's replay arrives, and the command does the same for replays that already have a server, so there is no need to run `replays:players` after it. Running the command again changes nothing.

### Lobby servers for replays shared before #789 (#847)

Replays shared before #789 have no lobby server, because no sender named one, so they make no players. `replays:guess-lobby-servers` gives each listed replay with no server the one its game is played on: Zero-K replays get `zero-k.info:8200`, Beyond All Reason replays get `server4.beyondallreason.info:8200`, and every other game gets `lobby.recoilengine.org:8200`. Then it works out the replay's players. Run it in `/srv/www/hub.coilbox.org/current` once the release with it is live, after `replays:account-numbers`:

1. `sudo -u www-data php artisan replays:guess-lobby-servers --dry-run` lists each replay, its game and the server it would get, and writes nothing.
2. `sudo -u www-data php artisan replays:guess-lobby-servers` gives them those servers.

A replay whose game's address no server in the list has is skipped and named in the output. Add the address on `/moderation/lobby-servers` and run the command again. `/moderation/lobby-servers` counts how many of each address's replays are guesses. A sender who later names a server replaces the guess. Running the command again changes nothing.

## Milestone times from analyses kept before #805

The hub keeps each team's milestone times when it keeps an analysis. Analyses kept before that need one run of `replays:milestone-times`, in `/srv/www/hub.coilbox.org/current`, once the release with it is live:

1. `sudo -u www-data php artisan replays:milestone-times --dry-run` lists the analysed replays it would do and writes nothing.
2. `sudo -u www-data php artisan replays:milestone-times` works their analysis facts out again from the kept logs and keeps the times.

Until then, map pages say "No data" for milestone times. Running it again changes nothing.

A replay whose kept log no longer reads is printed as an error, and the command exits with a failure after doing the rest. That replay has no milestone times until a new analysis is sent for it. Running the command again does not fix it.

### Help marks on milestone records (#807)

A map page's fastest players say when an ally gave the player's team units or resources first. Analyses kept before #807 do not hold the units allies gave, so their records show no help until the same two steps above run again after the #807 release. The command works out again only the analyses that lack it.

### Server replays listed before #960

The hub takes an analysis of a replay a dedicated server recorded, such as every Zero-K replay, only when it has kept the frame of the replay's first game over report. It keeps that when it lists a replay. Replays listed before need one run of `replays:page-facts --server`, in `/srv/www/hub.coilbox.org/current`, once the release with it is live:

1. `sudo -u www-data php artisan replays:page-facts --server --dry-run` lists the listed replays whose teams have no samples and writes nothing.
2. `sudo -u www-data php artisan replays:page-facts --server` reads each file again from its mirror and keeps the frame.

A replay whose teams have no samples but whose file holds no team at all is not a server's. It is read again on each run and changes nothing.

Since #962 a server's replay lasts until its first game over report, not the header's length. The same two steps fix replays listed before the #962 release, including ones the steps above already read. The dry run also lists each server replay whose length runs past its report. The second step sets the length and counts the replay again in its game and map totals. Run both steps again after the #962 release, even if you ran them for #960.

### Autohost replays listed before #964

Since #964 the hub checks analyses of Beyond All Reason replays an autohost recorded, which hold one statistics sample per team. Such a replay lasts until its first game over report, and the hub keeps that report's frame and the sample count a run should have. Replays listed before the #964 release need the same two steps, run again after that release, in `/srv/www/hub.coilbox.org/current`:

1. `sudo -u www-data php artisan replays:page-facts --server --dry-run` also lists each listed replay whose teams have one sample each, and writes nothing.
2. `sudo -u www-data php artisan replays:page-facts --server` reads each file again from its mirror. It keeps the report's frame and the sample counts, sets the length and counts the replay again in its game and map totals.

These replays have no kept analysis, so runners are offered them again. A runner that already reported a failure on one is not offered it again until its logger or recorder version changes.

## Counting finished units again

A team's finished unit count could be one short (#1056). Kept analyses still show, but keep the old count until they are worked out again. Once the release with the fix is live, run these in `/srv/www/hub.coilbox.org/current`:

1. `sudo -u www-data php artisan replays:analysis-facts --dry-run` lists every analysis kept in the old version and writes nothing.
2. `sudo -u www-data php artisan replays:analysis-facts` works each one out again from its kept log. It can be run again.

## Map figures from replays

Each map page's team sizes and faction win rates come from `replay_map_share`. Replays counted before the release that added them (#800) hold neither, so the page says "No data" for both until they are counted again. After that release, run these once in `/srv/www/hub.coilbox.org/current`:

1. `sudo -u www-data php artisan replays:map-totals --dry-run` lists the replays it would count.
2. `sudo -u www-data php artisan replays:map-totals` counts them.

## Map drawings from replays checked before #899

The replay check keeps what players drew on the map, which the unit map draws and the "Events and chat" tab lists. Replays checked before that have none until `replays:map-drawings` reads their files again from their mirrors. Run it in `/srv/www/hub.coilbox.org/current` once the release with it is live:

1. `sudo -u www-data php artisan replays:map-drawings --dry-run` lists the listed replays it would read and writes nothing.
2. `sudo -u www-data php artisan replays:map-drawings` reads them and says how many drawings each file gave.

A replay whose file cannot be fetched or read is printed as an error, and the command exits with a failure after doing the rest. Running it again reads only the replays that failed. To read one replay again, give its game id after the command name.

## Taking a map down, or putting it back (#986)

A map whose `listed` column is false has no page, no card on `/maps`, no entry in `GET /api/v1/maps` or the map lookup, and no line in the sitemap. A map pack that names it still shows it, marked taken down. The `asset_licence` rows for maps no longer decide this. They stay as the record of the August 2026 decision, and the migration that added `listed` unlisted every map one of them denied.

Run these in `/srv/www/hub.coilbox.org/current`, with the map's page address name (the part after `/map/`) in place of `the-slug`:

1. `sudo -u www-data php artisan tinker --execute="echo DB::table('map')->where('slug', 'the-slug')->update(['listed' => false]);"` takes the map down. It prints `1` when it found the map. Use `true` to put it back.
2. `sudo -u www-data php artisan tinker --execute="App\Support\HubCache::invalidate([App\Support\HubCache::MAPS]);"` clears the pages and listings that held the map. Without it the map stays visible until its cached pages expire.

## Start position counts on maps (#987)

`/maps` filters and sorts by `map.start_positions`, the number of start points a map has. The migration that added the column counted them for every map. A map the old release stores while the deploy runs keeps 0 until it is counted. Once the release with the column is live, run these in `/srv/www/hub.coilbox.org/current`:

1. `sudo -u www-data php artisan maps:start-positions --dry-run` lists each map whose count would change and writes nothing.
2. `sudo -u www-data php artisan maps:start-positions` sets them.
3. `sudo -u www-data php artisan tinker --execute="App\Support\HubCache::invalidate([App\Support\HubCache::MAPS]);"` clears the cached listings, if step 2 changed any map.

## ZK Library map downloads

`maps:zklib-downloads` adds the ZK Library's copy of each map (`cdn.zklib.nk0.dev`) as the map's first download source, with its SHA-256. It matches a copy to a map only when the hash equals `map.source_hash`, so a different build with the same filename is left out. It reads every page of the ZK Library before it writes, and running it again adds nothing twice. It is not scheduled. Run it again by hand when the ZK Library has archived more maps. Once the release with `map_download_source.sha256` is live, run these in `/srv/www/hub.coilbox.org/current`:

1. `sudo -u www-data php artisan maps:zklib-downloads --dry-run` counts what it would add and what it could not match, and writes nothing.
2. `sudo -u www-data php artisan maps:zklib-downloads` adds them and clears each changed map's cached page.

## Author names in map search (#989)

Map search finds a map by the people it credits through `map.author_names`. The migration that added the column left it empty, so until it is filled a search for an author finds nothing. Storing a map and merging authors keep it up to date. Once the release with the column is live, run these in `/srv/www/hub.coilbox.org/current`:

1. `sudo -u www-data php artisan maps:author-names --dry-run` lists each map whose names would change and writes nothing.
2. `sudo -u www-data php artisan maps:author-names` sets them.
3. `sudo -u www-data php artisan tinker --execute="App\Support\HubCache::invalidate([App\Support\HubCache::MAPS]);"` clears the cached listings.

## Staged pictures return 404

Staged pictures live in `shared/storage/app/staged-pictures`. PHP-FPM runs as `www-data`, so that folder must be group `www-data` and mode `2775`. Check it with `ls -ld /srv/www/hub.coilbox.org/shared/storage/app/staged-pictures`.

A folder showing `drwx--S---` is closed to `www-data`. It happens when the deploy user's artisan command creates the folder first. Fix it with `sudo chgrp www-data` and `sudo chmod 2775` on the folder. New installs create it with mode `0775` already.

## Discord firehose channel

The hub posts each new map, new game facts and new replay to one Discord channel, through the channel's webhook. With no webhook set it posts nothing. The queue worker sends the posts, so it must be running.

1. In Discord, open the channel's settings, then Integrations, then Webhooks, and make a new webhook. Copy its URL. Anyone holding the URL can post in the channel, so keep it out of the repository, logs and chats.
2. Add it to `/srv/www/hub.coilbox.org/shared/.env` as `DISCORD_FIREHOSE_WEBHOOK_URL=<the URL>`.
3. In `/srv/www/hub.coilbox.org/current` run `php artisan config:cache`, then `sudo systemctl reload php8.4-fpm`, then `php artisan queue:restart`.

A post Discord refuses, for example because the webhook was deleted, is kept in failed jobs (see [Failed jobs](#failed-jobs)).

## Page timing (#985)

Every web and API response carries a `Server-Timing` header with three entries: `app` is the time from the start of Laravel to the finished response, `db` is the time in database queries with the query count, and `cache` is the `HubCache` hits and misses. Read it with `curl -sI https://hub.coilbox.org/maps`, or in the Network tab of a browser's dev tools. A deploy turns it on, and the two steps below add the droplet's own logs. Neither is installed by a deploy, so run them by hand.

### Log request times in Nginx

`app` leaves out Nginx's queueing and the time to send the body. These two figures in the access log show both. `$request_time` is the whole request, and `$upstream_response_time` is the time PHP-FPM took.

1. `log_format` is allowed only in the `http` block. Make `/etc/nginx/conf.d/hub-timing.conf` with:

   ```
   log_format hubtiming '$remote_addr [$time_local] "$request" $status $body_bytes_sent '
                        'request_time=$request_time upstream_response_time=$upstream_response_time';
   ```

2. In the hub's site, `/etc/nginx/sites-available/hub.coilbox.org`, add this inside the `server` block:

   ```
   access_log /var/log/nginx/hub.coilbox.org.timing.log hubtiming;
   ```

3. Run `sudo nginx -t && sudo systemctl reload nginx`. Then `sudo tail /var/log/nginx/hub.coilbox.org.timing.log` shows the new lines.

### Log slow PHP requests

PHP-FPM can write the PHP stack of any request that runs longer than a time you choose. It shows where a slow page was when the time ran out. A pool is one set of workers, and the pool the hub uses is shared with tomjn.com, so its slow requests land in the same file.

1. Open the pool file, `/etc/php/8.4/fpm/pool.d/www.conf`, and set these two lines. Replace `<seconds>` with the threshold you want. Pages that take longer than it are logged:

   ```
   request_slowlog_timeout = <seconds>
   slowlog = /var/log/php8.4-fpm.slow.log
   ```

2. Run `sudo php-fpm8.4 -t && sudo systemctl reload php8.4-fpm`.
3. After a slow request, `sudo tail /var/log/php8.4-fpm.slow.log` shows its stack. Remove the two lines and reload to turn it off.

## Mirror signing key

The hub signs upload tokens and the mirror catalogue with one Ed25519 key. The secret half is `HUB_MIRROR_SECRET_KEY` in `shared/.env`. It never goes in the repository, a log or a chat.

### Make the key

1. Check out `github.com/tomjn/coilbox-mirror` on your own machine.
2. Run `php bin/keygen.php`. It prints a `secret_key` line and a public key. It writes no files.
3. Add the secret to `/srv/www/hub.coilbox.org/shared/.env` as `HUB_MIRROR_SECRET_KEY=<secret_key value>`.
4. Load it. `release.sh` caches config, so editing `.env` alone changes nothing. In `/srv/www/hub.coilbox.org/current` run `php artisan config:cache`, then `sudo systemctl reload php8.4-fpm`.
5. Run `php artisan mirrors:catalogue`. It prints `catalogue seq N` when the key works.
6. The hub publishes the public key at `/api/v1/mirrors/hub-key`. A new mirror's `setup.php` writes the production key in for the operator, so a new key also needs a mirror release with it in `src/HubDefaults.php`.

### Add or remove a mirror

An operator sets up their mirror with its `setup.php` page, then follows the link it gives to `/mirrors/new` while signed in to the hub. The hub asks the mirror to sign a challenge, and stores the request only when it proves its key. A moderator approves or rejects the request at `/moderation/mirrors`. Approval checks the key again.

The same page removes or switches on a mirror, checks any mirror's key on demand, and shows each mirror's health. Its add form is for mirrors set up by hand.

### Keep a sealed copy

Give the secret key, sealed, to a second trusted person. If the key is lost, nothing can sign for the hub and every mirror operator must add a new public key by hand. Record who holds the copy and the date in your own notes, not in a repository.

### Rotate the key

A mirror trusts every key it has ever seen the hub endorse, and it never forgets one. Treat an old key as live. Keep it secret even after you stop using it.

1. Make a new key with `php bin/keygen.php`.
2. Add the secret to `shared/.env` as `HUB_MIRROR_NEXT_SECRET_KEY=<secret_key value>`.
3. Run `php artisan config:cache` in `current`, then `sudo systemctl reload php8.4-fpm`.
4. From now on each catalogue carries the new public key, endorsed by the current key. Mirrors learn it when they sync.
5. Run `php artisan mirrors:status`. If it says `waiting for`, the listed mirrors have not yet synced a catalogue that carries the new key. Run it again later. A mirror that stays listed for good may be switched off in the database, because only enabled mirrors count.
6. When it says `safe to switch keys`, edit `shared/.env`. Put the new secret in `HUB_MIRROR_SECRET_KEY` and delete the `HUB_MIRROR_NEXT_SECRET_KEY` line.
7. Run `php artisan config:cache` in `current`, then `sudo systemctl reload php8.4-fpm`, then `php artisan mirrors:catalogue`.
8. Put the new public key in `src/HubDefaults.php` in the mirror repository and release it, so new mirrors trust it.
8. Give the new secret to the second trusted person in place of the old copy.
