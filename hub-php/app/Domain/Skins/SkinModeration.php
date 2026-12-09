<?php

namespace App\Domain\Skins;

use App\Data\Client;
use App\Data\DataException;
use App\Domain\Moderation\Meters;
use App\Domain\Moderation\Waiting;
use App\Domain\Points\CommunityPoints;
use App\Support\HubCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reporting a skin listing, and a moderator removing or restoring one (#978).
 * Removing only changes `state`, so the row, its owner and its picture are all
 * there to restore, and its repo stays taken. Copies of the skin players have
 * installed are not touched.
 */
final class SkinModeration
{
    public const MESSAGES = [
        'sent' => 'Reported. Thank you. A moderator will look at it.',
        'noReason' => 'Say what is wrong, in a sentence or two.',
        'notSaved' => 'That could not be sent. Try again in a few minutes.',
    ];

    /** The longest reason, the same as a gallery item report's. */
    public const MAX_REASON = 1000;

    /**
     * Files a report on a listed skin. The caller has checked the listing. An
     * open report on it already holds it, and a second is dropped without an
     * error, as for items.
     *
     * @return array{ok: bool, message: string}
     */
    public static function report(Client $client, string $reporterId, string $skinId, mixed $reason): array
    {
        $reason = trim(is_string($reason) ? $reason : '');
        if ($reason === '') {
            return ['ok' => false, 'message' => self::MESSAGES['noReason']];
        }
        try {
            $client->from('report')->insert([
                'skin_id' => $skinId,
                'kind' => Skins::KIND,
                'reason' => mb_substr($reason, 0, self::MAX_REASON),
                'reporter_id' => $reporterId,
            ])->execute();
        } catch (DataException $e) {
            report($e);

            return ['ok' => false, 'message' => self::MESSAGES['notSaved']];
        }

        return ['ok' => true, 'message' => self::MESSAGES['sent']];
    }

    /**
     * Takes a listing down and upholds every open report on it, each reporter
     * earning their points as for any upheld report. The caller has checked they
     * are a moderator and passes their client. Answers how many reports closed,
     * or null when there is no listed skin with this id.
     */
    public static function remove(Client $moderator, string $moderatorId, string $skinId): ?int
    {
        // The removal and the reports it upholds share one instant, which is how a restore finds them.
        $at = CarbonImmutable::now('UTC')->startOfMillisecond();
        $closed = DB::transaction(function () use ($moderator, $moderatorId, $skinId, $at) {
            if (! self::move($moderatorId, $skinId, 'listed', 'removed', 'removed', $at)) {
                return null;
            }
            $handled = $moderator->from('report')
                ->update(['handled_at' => Meters::iso($at), 'handled_by' => $moderatorId, 'outcome' => 'upheld'])
                ->eq('skin_id', $skinId)->is('handled_at', null)->select('id,reporter_id')->get();
            foreach ($handled as $row) {
                // A moderator does not earn points for upholding their own report.
                if ($row['reporter_id'] !== $moderatorId) {
                    CommunityPoints::award($row['reporter_id'], CommunityPoints::REPORT, (string) $row['id']);
                }
            }

            return count($handled);
        });
        if ($closed !== null) {
            self::changed($skinId);
        }

        return $closed;
    }

    /**
     * Lists a removed skin again and reopens the reports its removal upheld,
     * taking back the reporters' points, as restoring a gallery item does.
     * Reports decided at any other time stay decided. The caller has checked
     * they are a moderator. False when there is no removed skin with this id.
     */
    public static function restore(string $moderatorId, string $skinId): bool
    {
        $restored = DB::transaction(function () use ($moderatorId, $skinId) {
            $removedAt = DB::table('skin_decision')->where('skin_id', $skinId)->where('action', 'removed')
                ->orderByDesc('at')->orderByDesc('id')->value('at');
            if (! self::move($moderatorId, $skinId, 'removed', 'listed', 'restored', CarbonImmutable::now('UTC'))) {
                return false;
            }
            if ($removedAt !== null) {
                $ids = DB::table('report')->where('skin_id', $skinId)->where('outcome', 'upheld')
                    ->where('handled_at', $removedAt)->pluck('id')->all();
                DB::table('report')->whereIn('id', $ids)->update(['handled_at' => null, 'handled_by' => null, 'outcome' => null]);
                foreach ($ids as $id) {
                    CommunityPoints::revoke(CommunityPoints::REPORT, (string) $id);
                }
            }

            return true;
        });
        if ($restored) {
            self::changed($skinId);
        }

        return $restored;
    }

    /**
     * What the report queue and the trail show of each skin, by id.
     *
     * @param  list<string>  $ids
     * @return array<string, array{title: string, author: ?string, listed: bool}>
     */
    public static function reported(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('skin')->whereIn('id', $ids)->get(['id', 'title', 'author', 'state'])
            ->mapWithKeys(fn ($s) => [(string) $s->id => ['title' => (string) $s->title, 'author' => $s->author, 'listed' => $s->state === 'listed']])->all();
    }

    /**
     * The newest removals and restores, for the trail.
     *
     * @return list<array{skin_id: string, title: string, action: string, actor: ?string, at: string}>
     */
    public static function decisions(int $limit): array
    {
        return DB::table('skin_decision as d')->join('skin as s', 's.id', '=', 'd.skin_id')
            ->orderByDesc('d.at')->orderByDesc('d.id')->limit($limit)
            ->get(['d.skin_id', 's.title', 'd.action', 'd.actor', 'd.at'])
            ->map(fn ($d) => [
                'skin_id' => (string) $d->skin_id,
                'title' => (string) $d->title,
                'action' => (string) $d->action,
                'actor' => $d->actor === null ? null : (string) $d->actor,
                'at' => CarbonImmutable::parse((string) $d->at, 'UTC')->utc()->format('Y-m-d\TH:i:s.u\Z'),
            ])->all();
    }

    /** Changes the state and records who did, only from the state expected, so two moderators cannot both act. */
    private static function move(string $moderatorId, string $skinId, string $from, string $to, string $action, CarbonImmutable $at): bool
    {
        $now = $at->format('Y-m-d H:i:s.u');
        if (DB::table('skin')->where('id', $skinId)->where('state', $from)->update(['state' => $to, 'updated_at' => $now]) === 0) {
            return false;
        }
        DB::table('skin_decision')->insert(['skin_id' => $skinId, 'action' => $action, 'actor' => $moderatorId, 'at' => $now]);

        return true;
    }

    private static function changed(string $skinId): void
    {
        HubCache::invalidate([HubCache::skin($skinId)]);
        Waiting::forget();
    }
}
