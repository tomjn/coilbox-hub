<?php

namespace App\Domain\Mirrors;

use App\Domain\Points\CommunityPoints;
use App\Domain\Replays\ReplayUploads;
use App\Domain\Replays\TrackUploads;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Handles one signed mirror report from open to recorded (PROTOCOL.md
 * section 7). Only a mirror can send one: {@see handle()} checks the
 * mirror's signature before {@see record()} and {@see setHealth()} run.
 */
final class Reports
{
    /** @return array{status: int, body: array<string, mixed>} */
    public static function handle(string $body): array
    {
        $opened = Report::open($body);
        if (is_string($opened)) {
            return self::error(400, $opened);
        }

        try {
            // The mirror is looked up before the payload is trusted, because its key decides who signed.
            $mirror = DB::table('mirror')->where('id', $opened['mirror'])->first(['id', 'base_url', 'public_key', 'enabled']);
            if ($mirror === null || ! (bool) $mirror->enabled) {
                return self::error(403, 'unknown_mirror');
            }
            if (! Report::verify($opened['payloadBytes'], $opened['sig'], (string) $mirror->public_key)) {
                return self::error(403, 'bad_signature');
            }

            $payload = json_decode($opened['payloadBytes'], true);
            if (! is_array($payload) || ! Report::validate($payload)) {
                return self::error(400, 'bad_request');
            }

            $result = self::record($opened['mirror'], $payload);
            $outcome = $result['outcome'];
            if ($outcome === 'stale') {
                return self::error(409, 'stale');
            }
            if ($outcome === 'unknown_mirror') {
                return self::error(403, 'unknown_mirror');
            }
            if ($outcome !== 'recorded') {
                return self::error(503, 'unavailable');
            }

            // Replays and their tracks are only ever in MariaDB, whichever database holds the mirrors.
            // The next sync report carries the same hashes, so a failure here waits for that.
            try {
                ReplayUploads::received($opened['mirror'], $payload['held']);
                TrackUploads::received($opened['mirror'], $payload['held']);
            } catch (\Throwable $e) {
                Log::warning('Marking replays and tracks received after a report failed: '.$e->getMessage());
            }

            $check = is_array($result['check'] ?? null) ? $result['check'] : null;
            $healthy = HealthCheck::check((string) $mirror->base_url, $check, in_array('engine', $payload['kinds'] ?? [], true));
            $healthChanged = self::setHealth($opened['mirror'], $healthy);

            // Map and game pages are cached for a week. Their download lists
            // name the healthy mirrors holding each archive, so drop them when
            // that changed, and only then. Only game entries with download
            // lists, so unit pages stay cached.
            if (($result['changed'] ?? false) === true || $healthChanged) {
                HubCache::invalidate([HubCache::MAPS, HubCache::DOWNLOADS]);
            }

            // The report is already recorded, so a catalogue that cannot be rebuilt must not fail it.
            try {
                (new CatalogueStore(HubKeys::fromConfig()))->refresh();
            } catch (\Throwable $e) {
                Log::warning('Catalogue refresh after a report failed: '.$e->getMessage());
            }
        } catch (QueryException) {
            return self::error(503, 'unavailable');
        }

        return ['status' => 200, 'body' => ['ok' => true]];
    }

    /**
     * Records a mirror's report: lists the mirror's uploads, revives failed
     * ones it now holds, and records which listed archives it holds. Was
     * `record_mirror_report`.
     *
     * @param  array<string, mixed>  $payload
     * @return array{outcome: string, listed?: int, changed?: bool, check?: array{kind: string, size: int, filename: string}|null}
     */
    public static function record(string $mirrorId, array $payload): array
    {
        return DB::transaction(function () use ($mirrorId, $payload) {
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            // The row lock makes two reports from one mirror apply one after the other.
            $mirror = DB::table('mirror')->where('id', $mirrorId)->where('enabled', true)->lockForUpdate()->first();
            if ($mirror === null) {
                return ['outcome' => 'unknown_mirror'];
            }
            $sentAt = isset($payload['sent_at']) ? (int) $payload['sent_at'] : null;
            // An equal value is accepted. An upload report and a sync report can share a second.
            if ($sentAt !== null && $mirror->last_report_sent_at !== null && $sentAt < (int) $mirror->last_report_sent_at) {
                return ['outcome' => 'stale'];
            }
            $held = array_values(array_unique(array_map('strval', is_array($payload['held'] ?? null) ? $payload['held'] : [])));
            $kinds = is_array($payload['kinds'] ?? null) ? $payload['kinds'] : [];
            $features = is_array($payload['features'] ?? null) ? $payload['features'] : [];
            $number = fn (string $key) => isset($payload[$key]) ? (int) $payload[$key] : null;

            DB::table('mirror')->where('id', $mirrorId)->update([
                'last_report_at' => $now,
                'takes_engines' => in_array('engine', $kinds, true),
                'takes_replays' => in_array('replay', $kinds, true),
                'takes_tracks' => in_array('track', $kinds, true),
                'replaces_tracks' => in_array('track', $kinds, true) && in_array('replace_track', $features, true),
                'last_report_sent_at' => $sentAt,
                'last_catalogue_seq' => $number('catalogue_seq'),
                'last_catalogue_generated_at' => $number('catalogue_generated_at'),
            ]);

            $listing = ['state' => 'listed', 'listed_at' => $now, 'reserved_until' => null];
            $uploading = DB::table('archive')->where('state', 'uploading')->where('upload_mirror_id', $mirrorId)->whereIn('sha256', $held);
            $uploaders = (clone $uploading)->lockForUpdate()->get(['id', 'uploader', 'kind']);
            $listed = CatalogueChanges::touch($uploading, $listing, $now);
            foreach ($uploaders as $row) {
                // Engines are unofficial test builds, so listing one earns nothing.
                if ($row->kind !== 'engine') {
                    CommunityPoints::award($row->uploader, CommunityPoints::ARCHIVE, $row->id);
                }
            }

            // After the live uploads, so an upload in progress wins over an old
            // one. The newest failed row for each hash is the one tried, and one
            // that would clash with a row since is skipped.
            $revived = 0;
            $failed = DB::table('archive')->where('state', 'failed')->where('upload_mirror_id', $mirrorId)->whereIn('sha256', $held)
                ->orderBy('sha256')->orderByDesc('created_at')->orderBy('id')->get(['id', 'sha256', 'kind']);
            $tried = [];
            foreach ($failed as $row) {
                if (isset($tried[$row->sha256])) {
                    continue;
                }
                $tried[$row->sha256] = true;
                try {
                    $done = DB::transaction(fn () => CatalogueChanges::touch(
                        DB::table('archive')->where('id', $row->id)->where('state', 'failed'), $listing, $now,
                    ));
                    $revived += $done;
                    if ($done === 1 && $row->kind !== 'engine') {
                        CommunityPoints::award(DB::table('archive')->where('id', $row->id)->value('uploader'), CommunityPoints::ARCHIVE, $row->id);
                    }
                } catch (UniqueConstraintViolationException) {
                    // Something else took its hash, name or name and version.
                }
            }

            $holding = DB::table('archive')->where('state', 'listed')->whereIn('sha256', $held)->pluck('id')->all();
            $known = DB::table('archive_mirror')->where('mirror_id', $mirrorId)->whereIn('archive_id', $holding)->pluck('archive_id')->all();
            if ($known !== []) {
                DB::table('archive_mirror')->where('mirror_id', $mirrorId)->whereIn('archive_id', $known)->update(['last_seen_at' => $now]);
            }
            $new = array_values(array_diff($holding, $known));
            foreach (array_chunk($new, 500) as $chunk) {
                DB::table('archive_mirror')->insert(array_map(fn ($id) => [
                    'archive_id' => $id, 'mirror_id' => $mirrorId, 'first_seen_at' => $now, 'last_seen_at' => $now,
                ], $chunk));
            }

            $kept = DB::table('archive')->whereIn('sha256', $held)->pluck('id')->all();
            $gone = DB::table('archive_mirror')->where('mirror_id', $mirrorId)->whereNotIn('archive_id', $kept)->pluck('archive_id')->all();
            if ($gone !== []) {
                DB::table('archive_mirror')->where('mirror_id', $mirrorId)->whereIn('archive_id', $gone)->delete();
            }

            $candidates = DB::table('archive_mirror as am')->join('archive as a', 'a.id', '=', 'am.archive_id')
                ->where('am.mirror_id', $mirrorId)->where('a.state', 'listed')->get(['a.filename', 'a.kind', 'a.size'])->all();
            $pick = $candidates === [] ? null : $candidates[array_rand($candidates)];

            return [
                'outcome' => 'recorded',
                'listed' => $listed + $revived,
                'changed' => $listed + $revived + count($new) + count($gone) > 0,
                'check' => $pick === null ? null : ['kind' => $pick->kind, 'size' => (int) $pick->size, 'filename' => $pick->filename],
            ];
        });
    }

    /** Records whether a mirror passed the hub's check. Answers whether its health changed. Was `set_mirror_health`. */
    public static function setHealth(string $mirrorId, bool $healthy): bool
    {
        return DB::transaction(function () use ($mirrorId, $healthy) {
            $was = DB::table('mirror')->where('id', $mirrorId)->lockForUpdate()->value('healthy');
            if ($was === null) {
                return false;
            }
            DB::table('mirror')->where('id', $mirrorId)->update(['healthy' => $healthy, 'last_check_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

            return (bool) $was !== $healthy;
        });
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function error(int $status, string $code): array
    {
        return ['status' => $status, 'body' => ['error' => $code]];
    }
}
