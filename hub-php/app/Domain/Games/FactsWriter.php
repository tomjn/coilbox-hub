<?php

namespace App\Domain\Games;

use App\Data\Values;
use App\Domain\Firehose\Firehose;
use App\Domain\Points\CommunityPoints;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Decides and writes a game's facts from Coilbox (#994). It was the Postgres
 * function `submit_game_facts` until then, so it reads the submission as
 * Postgres read JSON: a member's text as `->>` gives it.
 *
 * The game row is locked first, so two submissions for one game queue. The
 * release and the units are decided against the rows held under that lock.
 */
final class FactsWriter
{
    /**
     * One game's facts, decided and written in one transaction. Answers one
     * entry per faction then one per unit, in the order sent. A unit or a side
     * the tables refuse costs only itself. Anything else refused, such as a
     * missing release, refuses the whole submission.
     *
     * @param  array<string, mixed>  $submission  {@see Submit::buildGameSubmission()}
     * @return list<array{kind: string, name: ?string, outcome: ?string, said: ?string}>
     *
     * @throws Refused when the game or its release is refused
     */
    public static function write(array $submission, ?string $submittedBy): array
    {
        // Read as Postgres read the JSON it was sent: objects kept as objects.
        $submission = json_decode(json_encode($submission, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $submission = $submission instanceof stdClass ? $submission : new stdClass;

        return DB::transaction(function () use ($submission, $submittedBy) {
            $now = Values::now();
            $shortname = self::text($submission, 'shortname');
            $game = $shortname === null ? null : DB::table('game')->where('shortname', $shortname)->lockForUpdate()->first();
            $isNew = $game === null;
            if ($game === null) {
                // The first report of a shortname creates the game.
                $startUnits = is_array($submission->start_units ?? null) ? self::texts($submission->start_units) : null;
                $id = (string) Str::uuid();
                DB::table('game')->insert(FactRows::stored('game', [
                    'id' => $id, 'shortname' => $shortname, 'display_name' => null, 'description' => null, 'links' => [],
                    'start_units' => $startUnits, 'submitted_by' => $submittedBy, 'conquest_factions' => [],
                    'created_at' => $now, 'updated_at' => $now,
                ]));
                $game = DB::table('game')->where('id', $id)->lockForUpdate()->first();
            }
            $gameId = (string) $game->id;
            $release = self::text($submission, 'release');
            $complete = self::boolean(self::text($submission, 'complete'));

            // Name, description and links fill only gaps. The base game and the
            // start units replace what is held when they are sent.
            $held = (array) $game;
            $links = is_array($submission->links ?? null) ? $submission->links : null;
            $values = [
                'display_name' => $held['display_name'] ?? self::text($submission, 'display_name'),
                'description' => $held['description'] ?? self::text($submission, 'description'),
            ];
            if (json_decode((string) $held['links'], true) === [] && $links !== null && $links !== []) {
                $values['links'] = $links;
            }
            $baseGame = trim((string) self::text($submission, 'base_game'), ' ');
            if ($baseGame !== '') {
                $values['base_game'] = $baseGame;
            }
            if (is_array($submission->start_units ?? null)) {
                $values['start_units'] = self::texts($submission->start_units);
            }
            self::updateGame($held, $values, $now);

            // The release. last_seen_at moves on every report.
            $version = DB::table('game_version')->where('game_id', $gameId)->where('version', $release)->lockForUpdate()->first();
            $isNew = $isNew || $version === null;
            if ($version === null) {
                DB::table('game_version')->insert(FactRows::stored('game_version', [
                    'game_id' => $gameId, 'version' => $release, 'first_seen_at' => $now, 'last_seen_at' => $now, 'reported_in_full' => false,
                ]));
            } else {
                DB::table('game_version')->where('id', $version->id)->update(['last_seen_at' => $now]);
            }

            $results = [];
            if (is_array($submission->factions ?? null)) {
                $results = self::factions($gameId, $submission->factions);
            }
            if (is_array($submission->icon_types ?? null)) {
                self::iconTypes($gameId, $submission->icon_types);
            }
            [$units, $refused] = self::units($gameId, $submission->units ?? null, $release, $complete, $now);
            array_push($results, ...$units);

            if ($complete) {
                // Retired rather than deleted, because an old replay still names it.
                $named = [];
                foreach (is_array($submission->units ?? null) ? $submission->units : [] as $entry) {
                    $name = self::text($entry->unit ?? null, 'name');
                    if ($name !== null) {
                        $named[] = $name;
                    }
                }
                $retire = DB::table('game_unit')->where('game_id', $gameId)->whereNull('removed_at');
                if ($named !== []) {
                    $retire->whereNotIn('unit_name', $named);
                }
                $retire->update(['removed_at' => $now, 'updated_at' => $now]);
                if (! $refused) {
                    DB::table('game_version')->where('game_id', $gameId)->where('version', $release)->update(['reported_in_full' => true]);
                }
            }

            // Factions are always accepted, so only units can show new facts.
            $reported = array_filter($units, fn (array $unit) => in_array($unit['outcome'], ['accepted', 'recorded'], true));
            if ($isNew || $reported !== []) {
                $points = CommunityPoints::award($submittedBy, CommunityPoints::GAME_FACTS, $gameId.':'.$release);
                // Points are given once per account and release, so a post marks facts that are new to the hub.
                if ($points > 0 || ($isNew && $submittedBy === null)) {
                    Firehose::gameFacts($submittedBy, (string) $shortname, $values['display_name'] ?? (string) $shortname, $release, $points);
                }
            }

            return $results;
        });
    }

    /**
     * The sides, brought in line with the submission: a side it names is
     * updated in place, a side it leaves out is deleted, and each is answered
     * by name.
     *
     * @param  list<mixed>  $factions
     * @return list<array<string, mixed>>
     */
    private static function factions(string $gameId, array $factions): array
    {
        $keys = [];
        foreach ($factions as $entry) {
            $key = self::text($entry, 'key');
            if ($key !== null) {
                $keys[] = $key;
            }
        }
        $gone = DB::table('game_faction')->where('game_id', $gameId);
        if ($keys !== []) {
            $gone->whereNotIn('key', $keys);
        }
        $gone->delete();

        $held = DB::table('game_faction')->where('game_id', $gameId)->pluck('id', 'key')->all();
        $seen = [];
        $results = [];
        foreach ($factions as $entry) {
            $key = self::text($entry, 'key');
            $name = self::text($entry, 'name');
            $outcome = 'accepted';
            $said = null;
            try {
                $row = ['game_id' => $gameId, 'key' => $key, 'name' => $name];
                FactRows::check('game_faction', $row);
                if (in_array($key, $seen, true)) {
                    // Named twice in one submission: the second is refused, as
                    // the plain insert on the identity index refuses it.
                    throw new Refused('duplicate key value violates unique constraint "game_faction_identity_idx"');
                }
                if (isset($held[$key])) {
                    DB::table('game_faction')->where('id', $held[$key])->update(['name' => $name]);
                } else {
                    $held[$key] = DB::table('game_faction')->insertGetId($row);
                }
                $seen[] = $key;
            } catch (Refused $e) {
                $outcome = 'refused';
                $said = $e->getMessage();
            }
            $results[] = ['kind' => 'faction', 'name' => $key, 'outcome' => $outcome, 'said' => $said];
        }

        return $results;
    }

    /**
     * The game's map icon types, replaced by the submission's list (#896).
     * `GameFacts` refuses a list that names one twice, so each name here is
     * new or held.
     *
     * @param  list<mixed>  $iconTypes
     */
    private static function iconTypes(string $gameId, array $iconTypes): void
    {
        $sizes = [];
        foreach ($iconTypes as $entry) {
            $name = self::text($entry, 'name');
            $size = self::property($entry, 'size');
            if ($name !== null && (is_int($size) || is_float($size))) {
                $sizes[$name] = (float) $size;
            }
        }
        $gone = DB::table('game_icon_type')->where('game_id', $gameId);
        if ($sizes !== []) {
            $gone->whereNotIn('name', array_map('strval', array_keys($sizes)));
        }
        $gone->delete();

        $held = DB::table('game_icon_type')->where('game_id', $gameId)->pluck('size', 'name')->all();
        foreach ($sizes as $name => $size) {
            $name = (string) $name;
            if (! array_key_exists($name, $held)) {
                DB::table('game_icon_type')->insert(['game_id' => $gameId, 'name' => $name, 'size' => $size]);
            } elseif ((float) $held[$name] !== $size) {
                DB::table('game_icon_type')->where('game_id', $gameId)->where('name', $name)->update(['size' => $size]);
            }
        }
    }

    /**
     * Each unit and its revision for this release. A unit the tables refuse
     * costs itself and not the units around it.
     *
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private static function units(string $gameId, mixed $entries, ?string $release, bool $complete, string $now): array
    {
        if ($entries === null) {
            return [[], false];
        }
        if (! is_array($entries)) {
            throw new Refused('cannot extract elements from an object');
        }
        // The game row is locked, so these are the rows to decide against.
        $held = [];
        foreach (DB::table('game_unit')->where('game_id', $gameId)->get(['id', 'unit_name', 'facts_digest']) as $unit) {
            $held[$unit->unit_name] = $unit;
        }
        $revisions = [];
        if ($release !== null) {
            foreach (DB::table('game_unit_revision')->join('game_unit', 'game_unit.id', '=', 'game_unit_revision.unit_id')
                ->where('game_unit.game_id', $gameId)->where('game_unit_revision.version', $release)
                ->pluck('game_unit_revision.unit_id') as $unitId) {
                $revisions[(int) $unitId] = true;
            }
        }

        $results = [];
        $refused = false;
        foreach ($entries as $entry) {
            $unit = $entry->unit ?? null;
            $name = self::text($unit, 'name');
            $outcome = null;
            $said = null;
            try {
                $digest = self::text($entry, 'facts_digest');
                $buildOptions = self::texts(self::property($unit, 'build_options'));
                $morphTargets = self::has($unit, 'morph_targets') ? $unit->morph_targets : [];
                $stats = self::has($unit, 'stats') && $unit->stats !== null ? $unit->stats : new stdClass;
                $facts = [
                    'full_name' => self::text($unit, 'full_name'),
                    'faction_key' => self::text($unit, 'faction_key'),
                    'build_options' => $buildOptions,
                    'morph_targets' => $morphTargets,
                    'stats' => $stats,
                    'facts_digest' => $digest,
                ];
                // On the unit and not its revision. Absent keeps the held one,
                // so a Coilbox that sends none never clears it.
                $icon = self::text($unit, 'icon_type');
                $iconColumn = $icon === null ? [] : ['icon_type' => $icon];
                $current = $held[$name] ?? null;
                if ($current === null) {
                    $row = ['game_id' => $gameId, 'unit_name' => $name, ...$facts, ...$iconColumn, 'source_version' => $release];
                    self::check('game_unit', $row);
                    self::check('game_unit_revision', ['version' => $release, ...$facts]);
                    $id = DB::table('game_unit')->insertGetId([
                        ...FactRows::stored('game_unit', $row),
                        'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $current = (object) ['id' => $id, 'unit_name' => $name, 'facts_digest' => $digest];
                    $held[$name] = $current;
                    $outcome = 'accepted';
                } elseif ($digest !== null && $current->facts_digest !== $digest) {
                    // Different facts under one identity: the newest reading wins.
                    $changes = [...$facts, ...$iconColumn, 'source_version' => $release];
                    self::check('game_unit', $changes);
                    self::check('game_unit_revision', ['version' => $release, ...$facts]);
                    DB::table('game_unit')->where('id', $current->id)->update([
                        ...FactRows::stored('game_unit', $changes),
                        'removed_at' => null, 'last_seen_at' => $now, 'updated_at' => $now,
                    ]);
                    $current->facts_digest = $digest;
                    $outcome = 'accepted';
                } elseif ($complete) {
                    DB::table('game_unit')->where('id', $current->id)->update(['removed_at' => null, 'last_seen_at' => $now, 'updated_at' => $now]);
                } else {
                    DB::table('game_unit')->where('id', $current->id)->update(['last_seen_at' => $now, 'updated_at' => $now]);
                }

                // The revision for this release: replaced when the facts were
                // accepted, written only if missing otherwise.
                $revision = ['unit_id' => $current->id, 'version' => $release, ...$facts];
                $exists = isset($revisions[(int) $current->id]);
                if ($outcome === 'accepted') {
                    self::check('game_unit_revision', $revision);
                    if ($exists) {
                        DB::table('game_unit_revision')->where('unit_id', $current->id)->where('version', $release)
                            ->update(FactRows::stored('game_unit_revision', $facts));
                    } else {
                        DB::table('game_unit_revision')->insert([...FactRows::stored('game_unit_revision', $revision), 'recorded_at' => $now]);
                    }
                } elseif (! $exists) {
                    self::check('game_unit_revision', $revision);
                    DB::table('game_unit_revision')->insert([...FactRows::stored('game_unit_revision', $revision), 'recorded_at' => $now]);
                    $outcome = 'recorded';
                } else {
                    $outcome ??= 'unchanged';
                }
                $revisions[(int) $current->id] = true;
            } catch (Refused $e) {
                $outcome = 'refused';
                $said = $e->getMessage();
                $refused = true;
            }
            $results[] = ['kind' => 'unit', 'name' => $name, 'outcome' => $outcome, 'said' => $said];
        }

        return [$results, $refused];
    }

    /**
     * The game row with the submission's changes, checked as a whole.
     *
     * @param  array<string, mixed>  $held  the stored row
     * @param  array<string, mixed>  $values
     */
    private static function updateGame(array $held, array $values, string $now): void
    {
        $changes = [...FactRows::stored('game', $values), 'updated_at' => $now];
        FactRows::check('game', FactRows::decoded([...$held, ...$changes]));
        DB::table('game')->where('id', $held['id'])->update($changes);
    }

    /** @param array<string, mixed> $row */
    private static function check(string $table, array $row): void
    {
        FactRows::check($table, json_decode(json_encode($row, JSON_THROW_ON_ERROR), true));
    }

    /** `->>`: the member as text, or null when absent or JSON null. */
    private static function text(mixed $object, string $key): ?string
    {
        if (! $object instanceof stdClass || ! property_exists($object, $key)) {
            return null;
        }
        $value = $object->{$key};

        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => $value,
            is_int($value), is_float($value) => json_encode($value),
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }

    private static function has(mixed $object, string $key): bool
    {
        return $object instanceof stdClass && property_exists($object, $key);
    }

    private static function property(mixed $object, string $key): mixed
    {
        return self::has($object, $key) ? $object->{$key} : null;
    }

    /**
     * `jsonb_array_elements_text`: each element as text. Null gives none,
     * anything else that is not an array is refused.
     *
     * @return list<?string>
     */
    private static function texts(mixed $array): array
    {
        if ($array === null) {
            return [];
        }
        if (! is_array($array)) {
            throw new Refused('cannot extract elements from a scalar');
        }

        return array_map(fn ($value) => self::text((object) ['v' => $value], 'v'), $array);
    }

    /** `::boolean`, with absent meaning false. */
    private static function boolean(?string $value): bool
    {
        if ($value === null) {
            return false;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new Refused('invalid input syntax for type boolean: "'.$value.'"');
        }

        return $parsed;
    }
}
