-- The game catalogue moved to MariaDB in #597, and the hub has read it there
-- since 19 November 2026. This drops Supabase's old copies (#613), `game`
-- included. #613 kept `game` until pictures and the hub mirrors had moved,
-- because their functions read it inside Postgres. Both have moved, the
-- picture functions went in 20261202120000, and the archive functions go in
-- #630. The hub no longer writes game rows to Supabase.
--
-- `archive.game_id` is the one reference into `game` from outside this area.
-- The archive tables are unused and #630 drops them, so the constraint goes
-- here rather than holding `game` until then.

alter table public.archive drop constraint archive_game_id_fkey;

drop view public.game_browse;

drop table public.game_download_offer;
drop table public.game_download_source;
drop table public.game_ownership_request;
drop table public.game_unit_revision;
drop table public.game_unit;
drop table public.game_faction;
drop table public.game_version;
drop table public.game;

drop function public.submit_game_facts;
drop function public.offer_game_download_sources;
drop function public.decide_game_download_offer;
drop function public.game_sample_units;
drop function public.game_row_visible;
drop function public.game_version_visible;
drop function public.game_unit_revision_visible;
drop function public.game_mirror_sources;
