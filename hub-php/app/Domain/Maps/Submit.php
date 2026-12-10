<?php

namespace App\Domain\Maps;

use App\Data\Client;
use App\Data\Tables;
use App\Data\Values;
use App\Domain\Firehose\Firehose;
use App\Domain\Points\CommunityPoints;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The database half of a map submission, `lib/maps/submit.ts`: the slug, the
 * alternative slug and the digest, then the decision and the write in one
 * transaction.
 */
final class Submit
{
    /** Maps one account may add in an hour, the trigger Postgres had on `map`. */
    private const MAPS_PER_HOUR = 5000;

    /**
     * @param  array<string, mixed>  $entry
     * @return array{entry: array<string, mixed>, slug: string, slug_alternative: string, facts_digest: string}
     */
    public static function build(array $entry): array
    {
        return [
            'entry' => $entry,
            'slug' => Slug::for($entry['map_name']),
            'slug_alternative' => Slug::alternative($entry['map_name']),
            'facts_digest' => Facts::digest($entry),
        ];
    }

    /**
     * The whole batch, decided and written in one transaction. Sorted by name
     * first, so two overlapping batches lock rows in one order and queue
     * rather than deadlock.
     *
     * @param  list<array{entry: array<string, mixed>, slug: string, slug_alternative: string, facts_digest: string}>  $submissions
     * @return array{ok: true, outcomes: array<string, array{outcome: string, said: string|null}>}|array{ok: false, rateLimited: bool}
     */
    public static function write(Client $client, array $submissions, string $submittedBy): array
    {
        // Only the hub's own server code writes the catalogue, after it has checked the token.
        if ($client->role() !== 'service_role') {
            return ['ok' => false, 'rateLimited' => false];
        }
        $ordered = $submissions;
        usort($ordered, fn (array $left, array $right) => Js::compare($left['entry']['map_name'], $right['entry']['map_name']) < 0 ? -1 : 1);

        try {
            $data = self::submit($ordered, $submittedBy);
        } catch (TooManyMaps) {
            return ['ok' => false, 'rateLimited' => true];
        } catch (QueryException $e) {
            report($e);

            return ['ok' => false, 'rateLimited' => false];
        }

        $outcomes = [];
        foreach ($data as $row) {
            $outcomes[$row['map_name']] = ['outcome' => $row['outcome'], 'said' => $row['said'] ?? null];
        }

        return ['ok' => true, 'outcomes' => $outcomes];
    }

    /**
     * Each map stored, replaced, left unchanged or refused, entry by entry.
     * One entry's refusal is that entry's alone. The rate limit refuses the
     * whole batch, and so does a database fault. It was the Postgres
     * function `submit_map_facts` until #994.
     *
     * @param  list<mixed>  $submissions
     * @return list<array{map_name: mixed, outcome: string|null, said: string|null}>
     *
     * @throws TooManyMaps when the account has added too many maps in the last hour
     */
    public static function submit(array $submissions, ?string $submittedBy): array
    {
        return DB::transaction(function () use ($submissions, $submittedBy) {
            $results = [];
            $posted = [];
            foreach ($submissions as $submission) {
                $entry = is_array($submission['entry'] ?? null) ? $submission['entry'] : [];
                $name = $entry['map_name'] ?? null;
                $outcome = null;
                $said = null;
                try {
                    [$outcome, $post] = DB::transaction(fn () => self::submitOne($submission, $entry, $submittedBy));
                    if ($post !== null) {
                        $posted[] = $post;
                    }
                } catch (Refused $e) {
                    $outcome = 'refused';
                    $said = $e->getMessage();
                }
                $results[] = ['map_name' => $name, 'outcome' => $outcome, 'said' => $said];
            }
            Firehose::maps($submittedBy, $posted);

            return $results;
        });
    }

    /**
     * One entry, inside its own savepoint. Answers the outcome, and the map
     * for the firehose when it is new or earned points.
     *
     * @param  array<string, mixed>  $submission
     * @param  array<string, mixed>  $entry
     * @return array{0: string, 1: array{name: string, slug: string, updated: bool, points: int}|null}
     */
    private static function submitOne(array $submission, array $entry, ?string $submittedBy): array
    {
        $now = Values::now();
        $name = (string) ($entry['map_name'] ?? '');
        $hash = $entry['source_hash'] ?? null;
        $version = (int) ($entry['catalog_version'] ?? 0);
        $digest = $submission['facts_digest'] ?? null;
        $facts = [
            'display_name' => $entry['display_name'] ?? null,
            'description' => $entry['description'] ?? null,
            'map_version' => $entry['map_version'] ?? null,
            'archive_filename' => $entry['archive_filename'] ?? null,
            'width_elmos' => $entry['width_elmos'] ?? null,
            'height_elmos' => $entry['height_elmos'] ?? null,
            'world_height_min' => $entry['world_height_min'] ?? null,
            'world_height_max' => $entry['world_height_max'] ?? null,
            'min_wind' => $entry['min_wind'] ?? null,
            'max_wind' => $entry['max_wind'] ?? null,
            'tidal_strength' => $entry['tidal_strength'] ?? null,
            'void_water' => $entry['void_water'] ?? null,
            'void_ground' => $entry['void_ground'] ?? null,
            'water_coverage' => $entry['water_coverage'] ?? null,
            'appearance' => ($entry['appearance'] ?? null) ?? (object) [],
            'source_archive' => $entry['source_archive'] ?? null,
            'catalog_version' => $version,
            'facts_digest' => $digest,
            'submitted_by' => $submittedBy,
        ];

        $held = self::heldMap($name);
        $outcome = null;
        if ($held === null) {
            self::refuseTooMany($submittedBy, $now);
            $slug = (string) ($submission['slug'] ?? '');
            if (DB::table('map')->where('slug', $slug)->exists()) {
                $slug = (string) ($submission['slug_alternative'] ?? '');
            }
            $row = ['id' => (string) Str::uuid(), 'map_name' => $name, 'slug' => $slug, ...$facts, 'source_hash' => $hash,
                'curated_tags' => [], 'seen_at' => $now, 'created_at' => $now, 'updated_at' => $now];
            self::insertRow('map', $row);
            $id = $row['id'];
            $outcome = 'stored';
        } else {
            $id = (string) $held['id'];
            if ($held['source_hash'] !== $hash) {
                if (! DB::table('map_source_conflict')->where('map_id', $id)->where('reported_source_hash', $hash)->exists()) {
                    self::insertRow('map_source_conflict', [
                        'map_id' => $id, 'source_archive' => $entry['source_archive'] ?? null,
                        'held_source_hash' => $held['source_hash'], 'reported_source_hash' => $hash,
                        'reported_by' => $submittedBy, 'at' => $now,
                    ]);
                }
                $outcome = 'conflict';
            } elseif ($version > (int) $held['catalog_version']) {
                self::updateMap($held, [...$facts, 'seen_at' => $now, 'updated_at' => $now]);
                $outcome = 'replaced';
            } elseif ($version < (int) $held['catalog_version'] || $held['facts_digest'] === $digest) {
                DB::table('map')->where('id', $id)->update(['seen_at' => $now, 'updated_at' => $now]);
                $outcome = 'unchanged';
            } else {
                $outcome = 'conflict';
            }
        }

        $post = null;
        if ($outcome === 'stored' || $outcome === 'replaced') {
            self::replaceDetails($id, $entry);
            $points = CommunityPoints::award($submittedBy, CommunityPoints::MAP, $id);
            if ($outcome === 'stored' || $points > 0) {
                $map = DB::table('map')->where('id', $id)->first(['display_name', 'map_name', 'slug']);
                $post = ['name' => (string) ($map->display_name ?? $map->map_name), 'slug' => (string) $map->slug,
                    'updated' => $outcome === 'replaced', 'points' => $points];
            }
        }

        return [$outcome, $post];
    }

    /** @return array<string, mixed>|null */
    private static function heldMap(string $name): ?array
    {
        $held = DB::table('map')->where('map_name', $name)->lockForUpdate()->first();

        return $held === null ? null : (array) $held;
    }

    /** The trigger Postgres had on `map` inserts. Thrown out of the batch, so the whole request is refused. */
    private static function refuseTooMany(?string $submittedBy, string $now): void
    {
        if ($submittedBy === null) {
            return;
        }
        $since = Values::stored(now('UTC')->subHour()->format('Y-m-d H:i:s.u'));
        if (DB::table('map')->where('submitted_by', $submittedBy)->where('created_at', '>', $since)->count() >= self::MAPS_PER_HOUR) {
            throw new TooManyMaps('Too many maps submitted in the last hour. Try again later.');
        }
    }

    /**
     * @param  array<string, mixed>  $held
     * @param  array<string, mixed>  $changes
     */
    private static function updateMap(array $held, array $changes): void
    {
        $after = array_merge($held, $changes);
        $after['appearance'] = json_decode(json_encode($after['appearance']), true);
        $after['curated_tags'] = json_decode((string) $held['curated_tags'], true);
        self::check('map', $after);
        $stored = [];
        foreach ($changes as $column => $value) {
            $stored[$column] = Values::write(Tables::COLUMNS['map'][$column], $value);
        }
        DB::table('map')->where('id', $held['id'])->update($stored);
    }

    /**
     * Points and credits, the old set replaced by the new, as a newer reading
     * of an archive may drop some.
     *
     * @param  array<string, mixed>  $entry
     */
    private static function replaceDetails(string $id, array $entry): void
    {
        DB::table('map_point')->where('map_id', $id)->delete();
        $points = [];
        foreach (is_array($entry['points'] ?? null) ? $entry['points'] : [] as $kind => $positions) {
            foreach (array_values(is_array($positions) ? $positions : []) as $ordinal => $point) {
                $row = [
                    'map_id' => $id, 'kind' => (string) $kind, 'ordinal' => $ordinal,
                    'x' => $point['x'] ?? null, 'z' => $point['z'] ?? null, 'y' => $point['y'] ?? null, 'meta' => $point['meta'] ?? null,
                ];
                self::check('map_point', $row);
                $points[] = self::stored('map_point', $row);
            }
        }
        foreach (array_chunk($points, 500) as $chunk) {
            DB::table('map_point')->insert($chunk);
        }
        DB::table('map')->where('id', $id)->update(['start_positions' => count(array_filter($points, fn (array $point) => $point['kind'] === 'start'))]);

        $creditedBefore = array_map('strval', DB::table('map_author')->where('map_id', $id)->pluck('key')->all());
        DB::table('map_author')->where('map_id', $id)->delete();
        $credits = Authors::credits(isset($entry['author']) ? (string) $entry['author'] : null);
        $aliases = AuthorNames::aliases(array_map(fn (string $raw) => Authors::key($raw), $credits));
        $authors = [];
        foreach ($credits as $raw) {
            $key = Authors::resolve(Authors::key($raw), $aliases);
            if (Tables::btrim($key) === '') {
                // A clan tag with no name behind it.
                continue;
            }
            $row = ['map_id' => $id, 'credit_index' => count($authors), 'raw' => $raw, 'key' => $key];
            self::check('map_author', $row);
            $authors[] = self::stored('map_author', $row);
        }
        if ($authors !== []) {
            DB::table('map_author')->insert($authors);
        }
        AuthorNames::store([$id]);
        AuthorNames::storeCrediting([...$creditedBefore, ...array_column($authors, 'key')]);
    }

    /**
     * A whole row checked as Postgres would and inserted. Answers its id.
     *
     * @param  array<string, mixed>  $row
     */
    private static function insertRow(string $table, array $row): int|string
    {
        self::check($table, json_decode(json_encode($row), true));
        foreach (Tables::UNIQUE[$table] ?? [] as $index => $columns) {
            $query = DB::table($table);
            foreach ($columns as $column) {
                $query->where($column, $row[$column] ?? null);
            }
            if ($query->exists()) {
                throw new Refused('duplicate key value violates unique constraint "'.$index.'"');
            }
        }
        $stored = self::stored($table, $row);
        if (isset($stored['id'])) {
            DB::table($table)->insert($stored);

            return $stored['id'];
        }

        return DB::table($table)->insertGetId($stored);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function stored(string $table, array $row): array
    {
        $types = Tables::COLUMNS[$table];
        $stored = [];
        foreach ($row as $column => $value) {
            $stored[$column] = Values::write($types[$column], $value);
        }

        return $stored;
    }

    /**
     * A row the map tables would refuse, refused with the words Postgres used,
     * which the client is sent.
     *
     * @param  array<string, mixed>  $row
     */
    private static function check(string $table, array $row): void
    {
        if (($violation = Tables::violation($table, $row)) !== null) {
            throw new Refused($violation->getMessage());
        }
    }
}
