-- Maps, map authors and map packs moved to MariaDB in #599, and the hub has
-- read them there since 19 November 2026. This drops Supabase's old copies
-- (#630). After it, the hub's area tables are all gone from Supabase, and
-- only sign in remains there until #603.

drop view public.map_browse;
drop view public.map_pack_entry;
drop view public.map_listing;
drop view public.author_map_count;
drop view public.author_display_name;
drop view public.author_spelling;

-- Functions before tables, since some take a table's row as their argument.
drop function public.map_facts;
drop function public.submit_map_facts;
drop function public.clear_map_facts;
drop function public.add_maps_to_pack;
drop function public.author_key;
drop function public.resolved_author_key;
drop function public.merge_author_keys;
drop function public.author_credits;
drop function public.map_mirror_status;
drop function public.map_mirror_sources;
drop function public.map_uploaded_at;
drop function public.url_path_segment;

-- Dropping a table drops its triggers and policies.
drop table public.map_source_conflict;
drop table public.map_ownership_request;
drop table public.map_download_source;
drop table public.map_mirror_host;
drop table public.map_pack_map;
drop table public.map_pack;
drop table public.map_point;
drop table public.map_author;
drop table public.author_alias;
drop table public.author_owner;
drop table public.author_name;
drop table public.map;

-- Trigger functions, and the functions the policies and defaults above called.
drop function public.enforce_map_submission_rate_limit;
drop function public.current_author_name;
drop function public.touch_updated_at;
drop function public.can_edit_map;
drop function public.is_moderator;
