-- A grant and a policy are two different layers, and issue #59 found a
-- production project holding grants these migrations never wrote: default
-- privileges on the hosted project were handing anon and authenticated
-- select on new tables in public, so report and moderator were readable
-- the moment RLS let anything through, with no grant standing in the way
-- first. pgTAP's behavioural tests never catch that, because they only run
-- against a database built from these migrations, where the grant was
-- always correctly absent. These assert the grants directly.

begin;
select plan(82);

create extension if not exists pgtap with schema extensions;

-- public.item: the public gallery. anon and authenticated both read it;
-- authenticated may delete outright, and insert and update are per column
-- rather than table wide (20260809151352, 20260809190500), so those are
-- checked on specific columns rather than at the table level. service_role
-- held nothing (issue #43) until it was given select to copy the rows into
-- MariaDB (#601).
select table_privs_are('public', 'item', 'anon', ARRAY['SELECT'],
  'anon can only select on item');
select table_privs_are('public', 'item', 'authenticated',
  ARRAY['SELECT', 'DELETE'],
  'authenticated can select and delete on item at the table level');
select table_privs_are('public', 'item', 'service_role', ARRAY['SELECT'],
  'service_role can only select on item, for the copy into MariaDB');

-- title: an author may publish and later edit it. Every column is also
-- selectable, from the table-wide select grant above.
select column_privs_are('public', 'item', 'title', 'authenticated',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'authenticated can insert and update item.title');
-- container: set once at publish time, never edited afterwards, so a
-- changed payload cannot appear under a URL already shared.
select column_privs_are('public', 'item', 'container', 'authenticated',
  ARRAY['SELECT', 'INSERT'],
  'authenticated can insert but not update item.container');
-- author_name: derived from the account at insert time (current_author_name
-- default), never supplied by the client at all.
select column_privs_are('public', 'item', 'author_name', 'authenticated',
  ARRAY['SELECT'],
  'authenticated can neither insert nor update item.author_name');

-- The map catalog (issue #182). Five tables the whole world may read and only
-- the routes may write, and one the routes keep to themselves.
--
-- The read side is table wide and every row, unlike public.asset, because a
-- catalog row describes a map that is already published everywhere else and
-- there is no queue in front of it. The write side is where the layers matter:
-- the routes compute slug, facts_digest and the author keys, so a client
-- holding the publishable key writing a row directly would produce one that is
-- unreachable by URL, reads as unchanged facts forever and is credited to
-- nobody. map_access.test.sql is what proves the behaviour of both.
--
-- No role holds delete on public.map, and #193 did not change that. Clearing a
-- map whose held facts are the wrong ones goes through
-- public.clear_map_facts, which is security definer and refuses a map nobody has
-- recorded a disagreement about, so the ability to remove a row exists inside
-- that one function and nowhere else. map_moderation.test.sql proves both halves.
select table_privs_are('public', 'map', 'anon', ARRAY['SELECT'],
  'anon can only select on map');
select table_privs_are('public', 'map', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on map, the same as anon');
select table_privs_are('public', 'map', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'service_role can read and write map, and cannot delete, since a superseded map is still a map that existed');

-- map_point and map_author are the two that hold a set rather than a row, so
-- the routes hold delete on them as well: a resubmission replaces a map's
-- points and credits, and one that loses a metal spot or a co-author has to
-- lose the row too.
select table_privs_are('public', 'map_point', 'anon', ARRAY['SELECT'],
  'anon can only select on map_point');
select table_privs_are('public', 'map_point', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on map_point');
select table_privs_are('public', 'map_point', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
  'service_role rewrites the points on a map, which means taking the old set away');

select table_privs_are('public', 'map_author', 'anon', ARRAY['SELECT'],
  'anon can only select on map_author');
select table_privs_are('public', 'map_author', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on map_author');
select table_privs_are('public', 'map_author', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
  'service_role rewrites the credits on a map for the same reason');

select table_privs_are('public', 'author_alias', 'anon', ARRAY['SELECT'],
  'anon can only select on author_alias, which a listing needs to group maps by author at all');
select table_privs_are('public', 'author_alias', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on author_alias');
-- Delete since #193, which is the one grant that issue needed. Unmerging two
-- keys is what the moderation page does when a merge turns out to be wrong, and
-- repointing is not a substitute: there is no key meaning "this person is
-- themselves", and author_alias_not_self_check refuses the row that would say so.
select table_privs_are('public', 'author_alias', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
  'service_role records that two keys are one person, and can withdraw the merge again');

-- public.game_download_source: where coilbox fetches a game (#396). Everybody
-- reads it, because a download link is the point of the table. The write side
-- is the opposite way round from map_mirror_host below: a mirror is the hub's
-- row about somebody else's server and service_role keeps it, while a download
-- source is the game's own fact and its owner writes it. Insert and delete and
-- no update, because a save replaces the list rather than editing a row.
select table_privs_are('public', 'game_download_source', 'anon', ARRAY['SELECT'],
  'anon can only select on game_download_source');
select table_privs_are('public', 'game_download_source', 'authenticated',
  ARRAY['SELECT', 'INSERT', 'DELETE'],
  'authenticated may add and remove a source and may never edit one in place');
select table_privs_are('public', 'game_download_source', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
  'service_role can repair a game''s download sources');

-- public.game_download_offer: a download source a client offered, held until a
-- person accepts it (#408). The one table in the game catalog that grants a
-- browser nothing at all, and the assertion that matters most in this file:
-- an offer is an instruction to fetch and run code, written by anybody who can
-- submit facts, so there must be no grant a reader could reach it through and
-- no policy that could let one past. A moderator's own session is included in
-- that - the queue is read with the secret key. Deciding is
-- decide_game_download_offer, which authenticated holds execute on and which
-- asks who is calling for itself.
select table_privs_are('public', 'game_download_offer', 'anon', ARRAY[]::name[],
  'anon has no table privilege on game_download_offer, so a held source is not one predicate from a reader');
select table_privs_are('public', 'game_download_offer', 'authenticated', ARRAY[]::name[],
  'authenticated has no table privilege on game_download_offer, a moderator''s own session included');
select table_privs_are('public', 'game_download_offer', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'service_role queues an offer and marks it decided, and can never delete the record of one');

select table_privs_are('public', 'map_mirror_host', 'anon', ARRAY['SELECT'],
  'anon can only select on map_mirror_host, since a download link is the point of the table');
select table_privs_are('public', 'map_mirror_host', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on map_mirror_host');
select table_privs_are('public', 'map_mirror_host', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'service_role turns a mirror off rather than deleting it, so the template that worked is still there');

-- public.map_listing: the kind of map each row is, worked out from what was
-- measured (issue #184). Select for all three, and nothing else for anybody. It
-- publishes no column public.map does not already hand every reader, and it is
-- security invoker, so the row level security on the table behind it applies to
-- whoever queries the view rather than to its owner. The routes read it too,
-- because #188 answers a lookup from it server side. map_listing.test.sql is
-- what proves each role really gets rows out of it.
select table_privs_are('public', 'map_listing', 'anon', ARRAY['SELECT'],
  'anon can only select on map_listing');
select table_privs_are('public', 'map_listing', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on map_listing');
select table_privs_are('public', 'map_listing', 'service_role', ARRAY['SELECT'],
  'service_role can only select on map_listing, since the tags are computed and nothing writes them');

-- public.map_browse: what the listing page filters and sorts on (issue #189).
-- A second view on top of map_listing rather than six more columns on it, so
-- the read a lookup makes does not pay for a page it never renders. The same
-- three select grants: anon and authenticated draw the page, and service_role
-- holds it for the reason map_listing grants it, though nothing reads it that
-- way today. map_browse.test.sql is what proves each column.
select table_privs_are('public', 'map_browse', 'anon', ARRAY['SELECT'],
  'anon can only select on map_browse');
select table_privs_are('public', 'map_browse', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on map_browse');
select table_privs_are('public', 'map_browse', 'service_role', ARRAY['SELECT'],
  'service_role can only select on map_browse, since every column on it is computed');

-- public.author_display_name: the one spelling a mapper is shown under (issue
-- #189). The same three select grants and for the same reasons. It publishes
-- nothing public.map_author does not, it is security invoker so the read all
-- policy on that table applies to whoever queries it, and service_role reads it
-- because public.map_facts joins it. map_browse.test.sql is what proves the
-- name it answers with.
select table_privs_are('public', 'author_display_name', 'anon', ARRAY['SELECT'],
  'anon can only select on author_display_name');
select table_privs_are('public', 'author_display_name', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on author_display_name');
select table_privs_are('public', 'author_display_name', 'service_role', ARRAY['SELECT'],
  'service_role can only select on author_display_name, since the name is computed and nothing writes it');

-- public.author_map_count: how many maps each author counts for (issue #193).
-- The merge list is ordered by it, so the useful merges surface first. The same
-- three select grants as the view beside it and for the same reason: it publishes
-- nothing public.map_author does not, and a count is something any reader could
-- arrive at themselves one page of credits at a time.
select table_privs_are('public', 'author_map_count', 'anon', ARRAY['SELECT'],
  'anon can only select on author_map_count');
select table_privs_are('public', 'author_map_count', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on author_map_count');
select table_privs_are('public', 'author_map_count', 'service_role', ARRAY['SELECT'],
  'service_role can only select on author_map_count, since the count is computed and nothing writes it');

-- public.author_spelling: every spelling under the key it counts as (issue
-- #442). The merge form offers these as the name to show. Read for everybody,
-- because public.author_display_name reads it as the invoker.
select table_privs_are('public', 'author_spelling', 'anon', ARRAY['SELECT'],
  'anon can only select on author_spelling');
select table_privs_are('public', 'author_spelling', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on author_spelling');
select table_privs_are('public', 'author_spelling', 'service_role', ARRAY['SELECT'],
  'service_role can only select on author_spelling, since every column on it is computed');

-- public.author_name: the name a moderator chose for an author (issue #442).
-- Read for everybody for the same reason. Written only by
-- public.merge_author_keys, which runs as service_role, and never deleted,
-- because unmerging leaves the person's chosen name in place.
select table_privs_are('public', 'author_name', 'anon', ARRAY['SELECT'],
  'anon can only select on author_name');
select table_privs_are('public', 'author_name', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on author_name');
select table_privs_are('public', 'author_name', 'service_role', ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'service_role can select, insert and update author_name and nothing else');

-- public.map_source_conflict: two clients disagreeing about what one archive
-- contains, and the same line asset_source_conflict draws. The reported hash
-- names facts nobody has checked and who reported them is not the public's
-- business, so a browser holds neither.
select table_privs_are('public', 'map_source_conflict', 'anon', ARRAY[]::name[],
  'anon holds no table privilege on map_source_conflict');
select table_privs_are('public', 'map_source_conflict', 'authenticated', ARRAY[]::name[],
  'authenticated holds no table privilege on map_source_conflict');
select table_privs_are('public', 'map_source_conflict', 'service_role', ARRAY['SELECT', 'INSERT'],
  'service_role records a disagreement and reads it back, and can neither change nor erase one');

-- The game catalog (issue #223). The same shape as the map catalog's: every
-- row world readable, writes for the routes alone, because facts_digest,
-- source_version and the faction keys are computed there. game_access.test.sql
-- is what proves the behaviour of both layers.
select table_privs_are('public', 'game', 'anon', ARRAY['SELECT'],
  'anon can only select on game');
select table_privs_are('public', 'game', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on game, the same as anon');
select table_privs_are('public', 'game', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'service_role can read and write game, and cannot delete, since a game is a record of something that exists');

select table_privs_are('public', 'game_version', 'anon', ARRAY['SELECT'],
  'anon can only select on game_version');
select table_privs_are('public', 'game_version', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on game_version, the same as anon');
select table_privs_are('public', 'game_version', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'service_role records releases as they are reported and cannot unreport one');

select table_privs_are('public', 'game_faction', 'anon', ARRAY['SELECT'],
  'anon can only select on game_faction');
select table_privs_are('public', 'game_faction', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on game_faction, the same as anon');
select table_privs_are('public', 'game_faction', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
  'service_role rewrites the faction list on a resubmission, which means taking the old set away');

select table_privs_are('public', 'game_unit', 'anon', ARRAY['SELECT'],
  'anon can only select on game_unit');
select table_privs_are('public', 'game_unit', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on game_unit, the same as anon');
select table_privs_are('public', 'game_unit', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'service_role updates current facts and marks units retired, and never deletes one');

select table_privs_are('public', 'game_unit_revision', 'anon', ARRAY['SELECT'],
  'anon can only select on game_unit_revision, since older versions of the stats are half the point');
select table_privs_are('public', 'game_unit_revision', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on game_unit_revision, the same as anon');
select table_privs_are('public', 'game_unit_revision', 'service_role',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'service_role writes what each version said, replacing a row re-extraction got wrong, and cannot erase one');

-- public.game_browse: what the games listing shows (issue #225). Select for all
-- three, and nothing else for anybody. It publishes nothing the catalog tables
-- do not already hand every reader, and it is security invoker so the read-all
-- policies behind it apply to whoever queries it. game_browse.test.sql is what
-- proves each column.
select table_privs_are('public', 'game_browse', 'anon', ARRAY['SELECT'],
  'anon can only select on game_browse');
select table_privs_are('public', 'game_browse', 'authenticated', ARRAY['SELECT'],
  'authenticated can only select on game_browse');
select table_privs_are('public', 'game_browse', 'service_role', ARRAY['SELECT'],
  'service_role can only select on game_browse, since every count on it is computed');

-- public.user_capability: who holds a capability is not public, and neither
-- is the fact that anybody does. Nobody gets a table grant, not even
-- authenticated or service_role. has_capability() reads it as its own definer,
-- and is_moderator() is one question asked of it (issue #101). This replaces
-- public.moderator, which that migration folded into this table. #102 settled
-- the two questions #101 left: a holder does not read their own capabilities
-- back, and only the table owner grants or revokes.
select table_privs_are('public', 'user_capability', 'anon', ARRAY[]::name[],
  'anon has no table privilege on user_capability');
select table_privs_are('public', 'user_capability', 'authenticated', ARRAY[]::name[],
  'authenticated has no table privilege on user_capability');
select table_privs_are('public', 'user_capability', 'service_role', ARRAY['SELECT'],
  'service_role can only select on user_capability, for the copy into MariaDB');

-- public.profile: the display name the hub owns (issue #429). Every grant is
-- per column. Anybody may read who an account is called, because the name is
-- already printed next to every item, and nothing else on the row: when an
-- account was made is not the public's business. The owner may change the
-- name and nothing else, profile_update_own narrows that to their own row, and
-- no role inserts or deletes, because the sign up trigger and the cascade from
-- auth.users are the only things that should.
select table_privs_are('public', 'profile', 'anon', ARRAY[]::name[],
  'anon holds no table wide privilege on profile');
select table_privs_are('public', 'profile', 'authenticated', ARRAY[]::name[],
  'authenticated holds no table wide privilege on profile, so it cannot insert or delete one');
select table_privs_are('public', 'profile', 'service_role', ARRAY['SELECT'],
  'service_role can only select on profile, for the copy into MariaDB');
select column_privs_are('public', 'profile', 'display_name', 'anon', ARRAY['SELECT'],
  'anon can read profile.display_name');
select column_privs_are('public', 'profile', 'display_name', 'authenticated', ARRAY['SELECT', 'UPDATE'],
  'authenticated can read and change profile.display_name');
select column_privs_are('public', 'profile', 'user_id', 'authenticated', ARRAY['SELECT'],
  'authenticated can read profile.user_id and cannot move a profile to another account');
select column_privs_are('public', 'profile', 'created_at', 'anon', ARRAY[]::name[],
  'anon cannot read when an account was made');

-- public.report: anyone may insert; only authenticated may select or
-- update, and report_read_moderators / report_handle_moderators are what
-- actually narrow that down to a moderator.
select table_privs_are('public', 'report', 'anon', ARRAY['INSERT'],
  'anon can only insert on report');
select table_privs_are('public', 'report', 'authenticated',
  ARRAY['SELECT', 'INSERT', 'UPDATE'],
  'authenticated can select, insert and update on report');
select table_privs_are('public', 'report', 'service_role', ARRAY['SELECT'],
  'service_role can only select on report, for the copy into MariaDB');

-- The drift issue #59 describes is not about these three tables in
-- particular, it is about whatever grants a table the moment it is
-- created. Prove the default itself is shut, not just its current effect,
-- by creating a table inside this rolled-back transaction and checking
-- what it starts with.
create table public._table_privileges_probe (id int);

select table_privs_are('public', '_table_privileges_probe', 'anon', ARRAY[]::name[],
  'a newly created table grants anon nothing by default');
select table_privs_are('public', '_table_privileges_probe', 'authenticated', ARRAY[]::name[],
  'a newly created table grants authenticated nothing by default');
select table_privs_are('public', '_table_privileges_probe', 'service_role', ARRAY[]::name[],
  'a newly created table grants service_role nothing by default');

select * from finish();
rollback;
