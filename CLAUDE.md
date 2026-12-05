@AGENTS.md

## The hub is the PHP app

The hub is the Laravel app in `hub-php/`, served from `https://hub.coilbox.org`. It is the only hub. Read `hub-php/AGENTS.md` before working there. Page, style, copy and API changes go in `hub-php/`.

The Next.js app in the repository root used to be the hub. Its pages and code are gone. All that is left is `next.config.ts` and a placeholder page. Its only remaining job on Vercel is to forward traffic to `hub.coilbox.org`. The forwarding is set up in `next.config.ts` but is not live, because Vercel paused the project before it was deployed. Pushes no longer deploy to Vercel, as `vercel.json` turns Git deployments off. Once Vercel allows it, the owner deploys by hand with `vercel deploy --prod` from the repo root, and that first deploy puts the forwarding live. The forwarding does this:

- Pages get a permanent redirect, keeping the path and query string.
- `/api/v1/*` and `/i/*` are proxied, not redirected. Installed copies of Coilbox call `coilbox-hub.vercel.app`, and their HTTP client drops the `Authorization` header on a redirect to another host.

Do not run the Next app or add pages to it. `AGENTS.md` above, which `next dev` writes, tells you to read the Next.js docs. That only matters if you edit `next.config.ts`. A Next.js "N" badge in the corner of a screenshot means the screenshot is not of the live hub.

## New data goes in MariaDB

Every table is in the hub's MariaDB. New tables, columns, views and functions go there, as Laravel migrations in `hub-php/database/migrations`. `hub-php/deploy/release.sh` runs them on the droplet when a release deploys. The hub no longer uses Supabase (#603).

## Local services

The hub's MariaDB and the PHP hub's dev server stay running after a session ends unless you stop them. Left running, they use memory other projects on this machine need.

1. Start them only with `scripts/local-services.sh up`. Add `mariadb` or `dev` to start one of them. `dev` runs the PHP hub at `http://localhost:8100`. A hook blocks `php artisan serve` and the other direct forms.
2. Run `scripts/local-services.sh status` first. If something is already running, the script leaves it alone and `down` will not stop it.
3. Run `scripts/local-services.sh down` before your final message. It stops only what `up` started. Do not use `pkill -f "artisan serve"`, which also kills dev servers in other projects.
4. Only the lead session starts services. A subagent that needs them asks the lead, or uses what is already running.
5. Do not hand work back with services still running unless the owner asked to use them. If they did, say so in the final message.

`up` with no argument starts MariaDB and the dev server.

A `SessionEnd` hook runs `down` as a fallback when no other Claude session is open in this checkout. It writes what it did to `.local-services/session-end.log`.
