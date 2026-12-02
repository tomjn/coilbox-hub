-- Picture records and the staging tier moved to the hub's MariaDB and the
-- droplet's disk in #598, and the hub has read them there since 19 November
-- 2026. The daily promotion asks the hub since #616. This drops Supabase's
-- old copies (#617). The `staged-pictures` bucket is emptied and deleted
-- through the Storage API, because Supabase refuses deletes from its storage
-- tables in SQL.
--
-- `has_capability`, `is_moderator`, `capability_access` and `user_capability`
-- stay for the other areas until #630.

-- Triggers on tables that outlive this migration, until #613 drops them.
drop trigger game_faction_adopt_logo on public.game_faction;
drop trigger game_refuse_reserved_staged_path on public.game;

-- Dropping `asset` drops its own triggers.
drop table public.asset_event;
drop table public.asset_withdrawal;
drop table public.asset_upload_ip;
drop table public.asset_source_conflict;
drop table public.asset_licence;
drop table public.staged_object_deletion;
drop table public.asset;

drop function public.approve_assets;
drop function public.reject_asset;
drop function public.return_asset;
drop function public.account_asset_bytes;
drop function public.asset_storage_usage;
drop function public.staged_pictures_bucket_bytes;
drop function public.unclaimed_staged_objects;
drop function public.acknowledge_source_conflict;
drop function public.approved_source_conflicts;
drop function public.reserve_staged_deletions;
drop function public.release_staged_deletions;
drop function public.clear_promoted_blob_paths;
drop function public.promote_assets;
drop function public.record_asset_withdrawn;
drop function public.asset_holds_staged_bytes;
drop function public.refuse_reserved_staged_paths;
drop function public.lock_staged_path;

-- Trigger functions.
drop function public.record_asset_event;
drop function public.record_asset_withdrawal;
drop function public.purge_asset_upload_ip;
drop function public.asset_refuse_reserved_staged_path;
drop function public.asset_refuse_unauthorised_takeover;
drop function public.refuse_safety_rejection_override;
drop function public.sync_faction_logo;
drop function public.adopt_faction_logo;
drop function public.game_refuse_reserved_staged_path;
