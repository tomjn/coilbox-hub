-- The hub mirrors, their archives and the catalogue moved to MariaDB in #600,
-- and the hub has read them there since 19 November 2026. This drops
-- Supabase's old copies (#630).

-- Functions before tables, since some take a table's row as their argument.
drop function public.begin_archive_upload;
drop function public.archive_upload_status;
drop function public.archive_duplicate;
drop function public.archive_moderation_row;
drop function public.catalogue_source;
drop function public.store_catalogue;
drop function public.record_mirror_report;
drop function public.set_mirror_health;
drop function public.remove_archive;
drop function public.report_archive_mismatch;
drop function public.dismiss_archive_mismatches;
drop function public.moderation_mirrors;
drop function public.moderation_archives;
drop function public.moderation_add_mirror;
drop function public.moderation_enable_mirror;
drop function public.moderation_remove_mirror;
drop function public.my_archives;

-- Dropping a table drops its triggers.
drop table public.archive_mismatch;
drop table public.archive_mirror;
drop table public.archive;
drop table public.mirror;
drop table public.catalogue_state;

-- Trigger functions, once their triggers are gone.
drop function public.bump_catalogue_changes;
drop function public.touch_archive_updated_at;
