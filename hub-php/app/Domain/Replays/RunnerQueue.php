<?php

namespace App\Domain\Replays;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The next replay a runner should take. There is no queue table. The answer is
 * worked out on each request from the replay, analysis, track, claim and failure
 * tables, so a replay is offered again as soon as the row that hid it is gone.
 */
final class RunnerQueue
{
    public const NEEDS = ['analysis', 'track', 'newer_analysis', 'newer_track', 'stats', 'newer_stats'];

    /** The needs a runner meets by making a stats file from the kept log and the listed track, with no engine run. */
    public const STATS_NEEDS = ['stats', 'newer_stats'];

    /** The reason a runner gives when the listed track lacks what it needs to make a stats file. */
    public const TRACK_UNUSABLE = 'track_unusable';

    /**
     * The next replay for the request. `$except` names replays this request
     * already tried and could not take, so the next one down is offered.
     *
     * @param  list<string>  $except
     * @return object{game_id: string, need: string}|null
     */
    public static function next(RunnerRequest $request, string $userId, array $except = []): ?object
    {
        foreach (self::NEEDS as $need) {
            $query = self::forNeed($need, $request, $userId);
            if ($query === null) {
                continue;
            }
            if ($except !== []) {
                $query->whereNotIn('replay.game_id', $except);
            }
            $found = $query->orderByDesc('replay.started_at')->orderBy('replay.game_id')->first(['replay.game_id']);
            if ($found !== null) {
                return (object) ['game_id' => $found->game_id, 'need' => $need];
            }
        }

        return null;
    }

    /**
     * How many listed replays have each need, for a runner on the hub's current versions and track format 1, ignoring claims and failures.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $request = new RunnerRequest(
            'counts', 'amd64-linux', (int) config('hub.runners.logger_version'), (int) config('hub.runners.recorder_version'), 1,
            statsVersion: (int) config('hub.runners.stats_version'),
        );
        $counts = [];
        $earlier = [];
        foreach (self::NEEDS as $need) {
            $query = self::forNeed($need, $request, null);
            if ($query === null) {
                $counts[$need] = 0;

                continue;
            }
            foreach ($earlier as $before) {
                $query->whereNotIn('replay.game_id', (clone $before)->select('replay.game_id'));
            }
            $counts[$need] = $query->count();
            $earlier[] = self::forNeed($need, $request, null);
        }

        return $counts;
    }

    /** The replays that have this need, or null when the request cannot take it. */
    private static function forNeed(string $need, RunnerRequest $request, ?string $userId): ?Builder
    {
        $query = self::base($request, $userId, ! in_array($need, self::STATS_NEEDS, true));
        $now = now('UTC')->format('Y-m-d H:i:s.u');

        switch ($need) {
            case 'analysis':
                return $query->whereNotExists(fn ($q) => $q->from('replay_analysis')->whereColumn('replay_analysis.game_id', 'replay.game_id'));
            case 'track':
                // The track route refuses any other format, so the run would be wasted.
                if ($request->trackFormat !== TrackFile::FORMAT || ReplayUploads::mirror(null, 'takes_tracks') === null) {
                    return null;
                }

                return $query
                    ->whereExists(fn ($q) => $q->from('replay_analysis')->whereColumn('replay_analysis.game_id', 'replay.game_id'))
                    ->whereNotExists(fn ($q) => $q->from('replay_track')
                        ->whereColumn('replay_track.game_id', 'replay.game_id')
                        ->where('replay_track.format_version', $request->trackFormat)
                        ->where(fn ($q) => $q->whereIn('replay_track.state', ['listed', 'checking'])
                            ->orWhere(fn ($q) => $q->where('replay_track.state', 'uploading')->where('replay_track.reserved_until', '>', $now))));
            case 'newer_analysis':
                // Both newer needs compare with the runner's own version, not the hub's wanted one, so a runner
                // below the wanted version still improves older replays and is never offered one it cannot improve.
                return $query->whereExists(fn ($q) => $q->from('replay_analysis')
                    ->whereColumn('replay_analysis.game_id', 'replay.game_id')
                    ->where('replay_analysis.logger_version', '<', $request->loggerVersion));
            case 'newer_track':
                if ($request->trackFormat !== TrackFile::FORMAT
                    || ReplayUploads::mirror(null, 'replaces_tracks') === null) {
                    return null;
                }

                return $query
                    ->whereExists(fn ($q) => $q->from('replay_track')
                        ->whereColumn('replay_track.game_id', 'replay.game_id')
                        ->where('replay_track.format_version', $request->trackFormat)
                        ->where('replay_track.state', 'listed')
                        ->where('replay_track.replacing', false)
                        ->whereNotNull('replay_track.recorder_version')
                        ->where('replay_track.recorder_version', '<', $request->recorderVersion))
                    ->whereNotExists(fn ($q) => $q->from('replay_track')
                        ->whereColumn('replay_track.game_id', 'replay.game_id')
                        ->where('replay_track.format_version', $request->trackFormat)
                        ->where('replay_track.replacing', true)
                        ->where(fn ($q) => $q->where('replay_track.state', 'checking')
                            ->orWhere(fn ($q) => $q->where('replay_track.state', 'uploading')->where('replay_track.reserved_until', '>', $now))));
            case 'stats':
                // An older runner sends no stats version and makes no stats files.
                if ($request->statsVersion === null) {
                    return null;
                }

                return self::statsReady($query)
                    ->whereNotExists(fn ($q) => $q->from('replay_stats')->whereColumn('replay_stats.game_id', 'replay.game_id'));
            case 'newer_stats':
                if ($request->statsVersion === null || $request->statsVersion < (int) config('hub.runners.stats_version')) {
                    return null;
                }

                return self::statsReady($query)
                    ->whereExists(fn ($q) => $q->from('replay_stats')
                        ->whereColumn('replay_stats.game_id', 'replay.game_id')
                        ->where('replay_stats.stats_version', '<', $request->statsVersion));
        }

        return null;
    }

    /**
     * Replays a runner can make a stats file for: a kept analysis, a listed
     * track recent enough to carry the unit type facts the kept log lacks, and
     * no stats file waiting for its check. A track a runner reported it could
     * not use is left out until a newer one replaces it, which `newer_track`
     * asks for first.
     */
    private static function statsReady(Builder $query): Builder
    {
        return $query
            ->whereExists(fn ($q) => $q->from('replay_analysis')->whereColumn('replay_analysis.game_id', 'replay.game_id'))
            ->whereExists(fn ($q) => self::statsTrack($q->from('replay_track')->whereColumn('replay_track.game_id', 'replay.game_id')))
            ->whereNotExists(fn ($q) => $q->from('replay_stats_submission')
                ->whereColumn('replay_stats_submission.game_id', 'replay.game_id')
                ->where('replay_stats_submission.state', 'checking'));
    }

    /** Narrows `replay_track` rows to a listed track a runner can make a stats file from. */
    public static function statsTrack(Builder $query): Builder
    {
        return $query
            ->where('replay_track.format_version', TrackFile::FORMAT)
            ->where('replay_track.state', 'listed')
            ->where('replay_track.replacing', false)
            ->where('replay_track.recorder_version', '>=', (int) config('hub.runners.stats_recorder_version'))
            ->whereNotExists(fn ($q) => $q->from('replay_work_failure')
                ->whereColumn('replay_work_failure.game_id', 'replay_track.game_id')
                ->whereColumn('replay_work_failure.track_sha256', 'replay_track.sha256')
                ->where('replay_work_failure.reason', self::TRACK_UNUSABLE));
    }

    /**
     * Listed replays on a mirror that can serve them, that nobody holds and the
     * runner has not failed at its versions, and that pass its restrictions.
     * A null `$userId` leaves out the claim and failure checks. The match length
     * and player limits are there to spare a runner long engine runs, so they
     * apply only when `$engineRun` is true.
     */
    private static function base(RunnerRequest $request, ?string $userId, bool $engineRun): Builder
    {
        $query = DB::table('replay')
            ->where('replay.state', 'listed')
            ->whereIn('replay.upload_mirror_id', fn ($q) => $q->select('mirror.id')->from('mirror')->where('mirror.enabled', true)->where('mirror.healthy', true));

        if ($userId !== null) {
            $query
                ->whereNotExists(fn ($q) => $q->from('replay_work_claim')
                    ->whereColumn('replay_work_claim.game_id', 'replay.game_id')
                    ->where('replay_work_claim.expires_at', '>', now('UTC')->format('Y-m-d H:i:s.u')))
                ->whereNotExists(fn ($q) => $q->from('replay_work_failure')
                    ->whereColumn('replay_work_failure.game_id', 'replay.game_id')
                    ->where('replay_work_failure.user_id', $userId)
                    ->where('replay_work_failure.runner', $request->runner)
                    ->where('replay_work_failure.logger_version', $request->loggerVersion)
                    ->where('replay_work_failure.recorder_version', $request->recorderVersion)
                    // A runner that updates its stats version is offered the replay again. An older runner's failures have none.
                    ->where(fn ($q) => $q->whereNull('replay_work_failure.stats_version')
                        ->orWhere('replay_work_failure.stats_version', $request->statsVersion)));
        }

        if ($request->gamesOnly !== null) {
            $query->whereIn('replay.game', $request->gamesOnly);
        }
        if ($request->gamesExcept !== null) {
            $query->whereNotIn('replay.game', $request->gamesExcept);
        }
        if ($request->enginesOnly !== null) {
            $query->whereIn('replay.engine', $request->enginesOnly);
        }
        if ($request->enginesExcept !== null) {
            $query->whereNotIn('replay.engine', $request->enginesExcept);
        }
        if ($engineRun && $request->maxDuration !== null) {
            $query->where('replay.duration', '<=', $request->maxDuration);
        }
        if ($engineRun && $request->maxPlayers !== null) {
            $query->where(DB::table('replay_player')
                ->selectRaw('count(*)')
                ->whereColumn('replay_player.game_id', 'replay.game_id')
                ->whereIn('replay_player.kind', ['player', 'ai']), '<=', $request->maxPlayers);
        }

        return $query;
    }
}
