# Coilbox Hub

The hub is the website behind [Coilbox](https://github.com/tomjn/coilbox), the desktop app. It holds content that players share, facts the app has read from games and maps, and the pages that show both. It is a Laravel app in `hub-php/`, live at https://hub.coilbox.org. It keeps its data in MariaDB and signs people in itself.

The Next.js app in the repository root used to be the hub. Only its `next.config.ts` and a placeholder page Next needs to build are left. On Vercel it redirects old `coilbox-hub.vercel.app` addresses to `hub.coilbox.org`, as set up in `next.config.ts`. See [Deployment and migrations](#deployment-and-migrations).

What the hub holds:

- A gallery of things players make in Coilbox. The kinds are in `GALLERY_KINDS` in `hub-php/app/Domain/Container/Container.php`: preset, challenge, setup-pack, scenario, blueprint and mod-project. Each item has a link that opens it in the app.
- A map catalog, with a page for each map and curated map packs.
- Game pages with factions, units and build trees, and a changes page that compares two releases of a game.
- The pictures and other files these pages show.

## Who uses it

- Visitors browse the gallery, maps and games without an account. Start at `/gallery`, `/maps` and `/games`. An item is at `/item/[id]`, a map at `/map/[slug]` and a game at `/games/[shortname]`. A game has its units at `/games/[shortname]/units`, its build tree at `/games/[shortname]/tree`, and release comparisons at `/games/[shortname]/changes` and `/games/[shortname]/units/[unit]/compare`.
- The Coilbox desktop app talks to the v1 API under `/api/v1`. It lists and imports items, sends facts about games and maps, and uploads pictures. An item imports through the link `coilbox://import?url=https://<host>/i/<id>`.
- Authors sign in at `/sign-in` with Discord, GitHub, Google or Twitch, then go to `/publish` to publish an item, then change or withdraw it from the item's page. `/account` lets them delete their account and everything they published.
- Game owners edit their game's page at `/games/[shortname]/edit`. Any signed in user can ask to own a game from its page, and a moderator decides at `/moderation/games`.
- Moderators work under `/moderation`: reports, pictures, ownership requests, maps, map packs, authors, users and a trail of what was done to pictures. `/ops` shows users, downloads and storage. Both return 404 unless the signed in account holds the `can_moderate` capability.

The public ways in that are not pages for people:

- `/developers` documents the API.
- `/feed.xml` is an Atom feed of the newest gallery items.
- `/sitemap.xml` lists the public pages.

## Run it locally

You need PHP 8.3 or later with the GD extension, [Composer](https://getcomposer.org), [bun](https://bun.sh), and a container runtime that the `docker` command talks to, such as Docker Desktop or colima. The script in step 2 also uses `lsof` and `pgrep`.

1. Install the dependencies and build the CSS and JavaScript.

   ```
   cd hub-php
   composer install
   bun install
   bun run build
   ```

2. Start MariaDB from the repository root. It listens on port 3307.

   ```
   scripts/local-services.sh up mariadb
   ```

3. In `hub-php`, copy `deploy/env.example` to `.env`, then run `php artisan key:generate`. Then create the tables, and add three made up games if you want something to look at.

   ```
   php artisan migrate
   php artisan db:seed
   ```

4. Start the hub at http://localhost:8100.

   ```
   scripts/local-services.sh up dev
   ```

   `scripts/local-services.sh up` with no argument starts both. `php artisan serve --port=8100` in `hub-php` also works.

5. Stop what you started.

   ```
   scripts/local-services.sh down
   ```

`scripts/local-services.sh status` shows what is running. The script runs `php artisan serve` in the background with its log at `.local-services/dev.log`. `down` stops only what `up` started. The project's agent instructions in `CLAUDE.md` require this script instead of `php artisan serve`, because left running they use memory other projects need. You can run those yourself and stop them when you finish.

### Signing in locally

On `/sign-in`, a local hub has a form that signs in with any name. The same name gives the same account. It exists only with `APP_ENV=local`, and only answers a browser on the same machine.

### Getting data in

`php artisan db:seed` adds three made up games and nothing else. To get real data in, run the Coilbox desktop app against your local hub. It posts game and map facts through `/api/v1/games/facts` and `/api/v1/maps`. The app has one configurable address, the hub, so point it at `http://localhost:8100`.

## Tests and checks

Run the hub's tests from `hub-php`:

```
php artisan test
```

They run on SQLite in memory locally and make no network calls. CI runs them on MariaDB 11.8 after `php artisan migrate`, so write queries both accept.

To check a change against a running hub, see "Checking a change" in `hub-php/AGENTS.md`.

CI in `.github/workflows/ci.yml` also runs these from the repository root, for the redirect app and the files the hub copies from Coilbox:

```
bun run check:vendor
bun run typecheck
bun run build
```

`check:vendor` compares the files in `hub-php/resources/vendor` with their originals in the Coilbox repository. It needs network access and fails when either side has changed. `bun run sync:vendor` copies them again.

## Deployment and migrations

A push to `main` that changes `hub-php/` runs `.github/workflows/deploy-php.yml`. It builds the CSS and JavaScript, runs the tests, copies the release to the DigitalOcean droplet and switches the site to it. `hub-php/deploy/README.md` says how the droplet is set up and how to roll back. Each deploy runs `php artisan migrate --force` before the new release goes live, so a migration must keep working with the release that is still live. Renaming or removing a column takes two deploys.

New tables and columns go in MariaDB, as Laravel migrations in `hub-php/database/migrations`.

Pushes do not deploy to Vercel, because `vercel.json` turns Git deployments off. The owner deploys the redirect app by hand with `vercel deploy --prod`. It forwards pages to `hub.coilbox.org` and proxies `/api/v1/*` and `/i/*` there, because installed copies of Coilbox still call `coilbox-hub.vercel.app` and drop their `Authorization` header on a redirect to another host. The rest of the Vercel project, including its environment variables, is not in this repository.

## Repository map

- `hub-php/` is the hub. `hub-php/AGENTS.md` describes its code layout and how to work on it.
- `scripts/` holds `local-services.sh`, `sync-vendor.ts`, the Vercel build check and `mirrors-e2e.sh`, an end to end check of uploads through two local mirrors.
- `next.config.ts` holds the Vercel redirects, and `app/` the placeholder page Next needs to build.
- `docs/superpowers/` holds working plans and specs for past features.

There is no `CONTRIBUTING.md` or licence file in the repository.
