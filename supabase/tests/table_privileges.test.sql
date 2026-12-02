-- A grant and a policy are two different layers, and issue #59 found a
-- production project holding grants these migrations never wrote: default
-- privileges on the hosted project were handing anon and authenticated
-- select on new tables in public, so report and moderator were readable
-- the moment RLS let anything through, with no grant standing in the way
-- first. pgTAP's behavioural tests never catch that, because they only run
-- against a database built from these migrations, where the grant was
-- always correctly absent. These assert the grants directly.

begin;
select plan(3);

create extension if not exists pgtap with schema extensions;

-- The drift issue #59 describes is about whatever grants a table the
-- moment it is created. The hub's tables have all left Supabase (#630), but
-- the project stays until #603, so prove the default itself is shut by
-- creating a table inside this rolled-back transaction and checking what it
-- starts with.
create table public._table_privileges_probe (id int);

select table_privs_are('public', '_table_privileges_probe', 'anon', ARRAY[]::name[],
  'a newly created table grants anon nothing by default');
select table_privs_are('public', '_table_privileges_probe', 'authenticated', ARRAY[]::name[],
  'a newly created table grants authenticated nothing by default');
select table_privs_are('public', '_table_privileges_probe', 'service_role', ARRAY[]::name[],
  'a newly created table grants service_role nothing by default');

select * from finish();
rollback;
