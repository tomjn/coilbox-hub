-- Published items, reports, profiles and moderator capabilities moved to
-- MariaDB in #601, and the hub has read them there since 19 November 2026.
-- Sign in has run on the hub since 20 November, and the hub gives a new
-- account its profile itself. This drops Supabase's old copies (#630).
--
-- `is_moderator` stays until 20261202140200, because the map tables' policies
-- still call it, and so does `current_author_name`, a default on one of them.

drop trigger profile_on_sign_up on auth.users;

drop view public.item_facet;

-- Functions before tables, since some take a table's row as their argument.
drop function public.set_item_featured;
drop function public.has_capability;
drop function public.capability_access;
drop function public.capabilities_require_second_factor;
drop function public.moderator_accounts;
drop function public.clone_count;
drop function public.record_item_imported;
drop function public.seed_profile;

-- Dropping a table drops its triggers and policies.
drop table public.report;
drop table public.item;
drop table public.profile;
drop table public.user_capability;

-- Trigger functions, once their triggers are gone.
drop function public.profile_on_sign_up;
drop function public.enforce_publish_rate_limit;
drop function public.dedupe_open_report;
