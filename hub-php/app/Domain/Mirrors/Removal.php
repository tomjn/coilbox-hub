<?php

namespace App\Domain\Mirrors;

use App\Data\Tables;
use App\Data\Values;
use App\Domain\Account\Caller;
use App\Domain\Moderation\Access;
use App\Domain\Points\CommunityPoints;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Removing an uploaded archive and closing its mismatch reports (#993). A
 * moderator removes a listed archive for any reason. Its uploader or the
 * game's owner may only withdraw it. Only a moderator closes reports.
 * {@see removeArchive()} and {@see dismissMismatches()} check this
 * themselves. A removed archive leaves every mirror on its next sync, and
 * its hash and name can never be uploaded again.
 */
final class Removal
{
    /** The reasons a moderator picks from. The catalogue sends the code to every mirror. */
    public const MODERATOR_REASONS = [
        'broken' => 'Broken, or will not load',
        'wrong_facts' => 'Not what it says it is',
        'rights' => 'Shared without the author\'s permission',
        'harmful' => 'Harmful or abusive',
        'other' => 'Something else, say why in the note',
    ];

    /** Every reason, as a person reads it afterwards. */
    public const LABELS = [
        'withdrawn' => 'Withdrawn by its uploader or the game\'s owner',
        'broken' => 'Broken, or will not load',
        'wrong_facts' => 'Not what it says it is',
        'rights' => 'Shared without the author\'s permission',
        'harmful' => 'Harmful or abusive',
        'other' => 'Removed by a moderator',
    ];

    private const REASONS = ['withdrawn', 'broken', 'wrong_facts', 'rights', 'harmful', 'other'];

    private const MESSAGES = [
        'removed' => 'Removed. The hub stopped linking it, and mirrors delete it on their next sync.',
        'not_allowed' => 'You cannot remove this archive.',
        'not_listed' => 'Only an archive that is listed can be removed.',
        'not_found' => 'That archive no longer exists.',
        'bad_reason' => 'Pick a reason.',
        'note_required' => 'Say why in the note.',
        'note_too_long' => 'The note can be at most 2000 characters.',
    ];

    /** @return array{ok: bool, message: string} */
    public static function remove(Caller $client, string $id, string $reason, ?string $note): array
    {
        try {
            $outcome = self::removeArchive($client, $id, $reason, $note);
        } catch (QueryException) {
            $outcome = null;
        }

        if ($outcome === 'removed') {
            // Map and game pages are cached for a week and list this archive's mirror copies.
            HubCache::invalidate([HubCache::MAPS, HubCache::GAMES]);
        }

        return [
            'ok' => $outcome === 'removed',
            'message' => is_string($outcome) && isset(self::MESSAGES[$outcome])
                ? self::MESSAGES[$outcome]
                : 'It could not be removed just now. Try again.',
        ];
    }

    /** @return array{ok: bool, message: string} */
    public static function dismiss(Caller $client, string $archiveId): array
    {
        try {
            $count = self::dismissMismatches($client, $archiveId);
        } catch (QueryException) {
            return ['ok' => false, 'message' => 'The reports could not be dismissed just now. Try again.'];
        }

        return is_int($count) && $count > 0
            ? ['ok' => true, 'message' => $count === 1 ? 'Dismissed 1 report.' : "Dismissed $count reports."]
            : ['ok' => false, 'message' => 'There were no open reports to dismiss.'];
    }

    /**
     * Removes or withdraws a listed archive. Answers `removed` or why not.
     * Was `remove_archive`.
     */
    public static function removeArchive(?Caller $client, string $id, ?string $reason, ?string $note): string
    {
        $user = $client?->userId();
        if ($user === null) {
            return 'not_allowed';
        }
        $moderator = Access::isModerator($client);
        // Ids are stored in lower case. One that is not an id matches no row.
        $id = strtolower($id);
        $note = Tables::btrim($note ?? '');
        $note = $note === '' ? null : $note;

        return DB::transaction(function () use ($id, $reason, $note, $user, $moderator) {
            $archive = DB::table('archive')->where('id', $id)->lockForUpdate()->first();
            if ($archive === null) {
                return 'not_found';
            }
            if ($reason === null || ! in_array($reason, self::REASONS, true)) {
                return 'bad_reason';
            }
            $owner = $archive->game_id === null ? null : DB::table('game')->where('id', $archive->game_id)->value('owner_user_id');
            if (! $moderator) {
                if ($reason !== 'withdrawn' || ($archive->uploader !== $user && $owner !== $user)) {
                    return 'not_allowed';
                }
                // A note is for moderators to read. Nobody else writes one.
                $note = null;
            }
            if ($archive->state !== 'listed') {
                return 'not_listed';
            }
            if ($reason === 'other' && $note === null) {
                return 'note_required';
            }
            if ($note !== null && mb_strlen($note) > 2000) {
                return 'note_too_long';
            }
            $now = Values::now();
            CatalogueChanges::touch(DB::table('archive')->where('id', $id), [
                'state' => 'removed', 'removed_at' => $now, 'removal_reason' => $reason, 'removal_note' => $note, 'removed_by' => $user,
            ], $now);
            self::handle($id, $user, 'removed', $now);
            CommunityPoints::revoke(CommunityPoints::ARCHIVE, $id);

            return 'removed';
        });
    }

    /** Closes an archive's open mismatch reports for a moderator. Answers how many. Was `dismiss_archive_mismatches`. */
    public static function dismissMismatches(?Caller $client, string $archiveId): int
    {
        $user = $client?->userId();
        if ($user === null || ! Access::isModerator($client)) {
            return 0;
        }

        return DB::transaction(fn () => self::handle(strtolower($archiveId), $user, 'dismissed', Values::now()));
    }

    /** Closes an archive's open mismatch reports, clearing the addresses. Answers how many. */
    private static function handle(string $archiveId, string $user, string $how, string $now): int
    {
        return DB::table('archive_mismatch')->where('archive_id', $archiveId)->whereNull('handled_at')
            ->update(['handled_at' => $now, 'handled_by' => $user, 'handled_how' => $how, 'ip' => null]);
    }

    /** Human words for a field name in a mismatch report. */
    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'kind' => 'Kind',
            'shortname' => 'Shortname',
            'internal_name' => 'Name',
            'version' => 'Version',
            default => $field,
        };
    }
}
