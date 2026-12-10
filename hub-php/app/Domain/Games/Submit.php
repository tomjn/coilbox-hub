<?php

namespace App\Domain\Games;

use App\Data\Client;
use Illuminate\Database\QueryException;

/**
 * The database half of a game facts submission, `lib/games/submit.ts`: the
 * digest the hub works out for itself, and the one call that decides and
 * writes the whole game in {@see FactsWriter}, because one request touches
 * five tables and a retirement pass that needs the whole unit list.
 *
 * Only the secret key could call the Postgres functions these were before
 * #994, so they still take the admin client and refuse any other.
 */
final class Submit
{
    /**
     * The digest over one unit's facts. The name is inside the hash. Build
     * options and morph targets are sorted here by code unit, never by locale,
     * so a developer's machine and the server compute one digest. The icon
     * type is in only when sent, so a unit sent without one digests as it did
     * before icons (#896).
     */
    public static function unitDigest(array $unit): string
    {
        $buildOptions = Js::sortCodeUnits(array_values(array_unique($unit['build_options'])));
        $morphTargets = $unit['morph_targets'];
        usort($morphTargets, fn ($a, $b) => self::compareInto((string) self::into($a), (string) self::into($b)));

        $facts = [
            'name' => $unit['name'],
            'fullName' => $unit['full_name'],
            'factionKey' => $unit['faction_key'],
            'buildOptions' => $buildOptions,
            'stats' => self::asObject($unit['stats']),
            'morphTargets' => $morphTargets,
        ];
        if (($unit['icon_type'] ?? null) !== null) {
            $facts['iconType'] = $unit['icon_type'];
        }
        $canonical = Js::canonicalJson($facts);

        return hash('sha256', $canonical);
    }

    /**
     * The parsed facts with each unit's digest filled in, in the shape
     * {@see FactsWriter} reads.
     *
     * @param  array  $submission  {@see GameFacts::parse()}'s submission without `downloads`
     */
    public static function buildGameSubmission(array $submission): array
    {
        $submission['units'] = array_map(
            fn (array $unit) => ['unit' => self::wireUnit($unit), 'facts_digest' => self::unitDigest($unit)],
            $submission['units'],
        );

        return $submission;
    }

    /**
     * The whole game, decided and written in one call. Answers come back in
     * request order, factions first, so a caller zips against its own request.
     *
     * @return array{ok: true, results: list<array>}|array{ok: false}
     */
    public static function submitGameFacts(Client $client, array $submission, string $submittedBy): array
    {
        if ($client->role() !== 'service_role') {
            return ['ok' => false];
        }
        try {
            $data = FactsWriter::write($submission, $submittedBy);
        } catch (Refused|QueryException $e) {
            report($e);

            return ['ok' => false];
        }

        $written = [];
        foreach ($data as $row) {
            $written[$row['kind'].':'.$row['name']] = $row;
        }

        $results = [];
        $push = function (string $kind, string $name) use ($written, &$results) {
            $row = $written[$kind.':'.$name] ?? null;
            if ($row !== null) {
                $result = ['kind' => $kind, 'name' => $name, 'outcome' => $row['outcome']];
                if (($row['said'] ?? null) !== null && $row['said'] !== '') {
                    $result['said'] = $row['said'];
                }
                $results[] = $result;
            }
        };
        foreach ($submission['factions'] ?? [] as $faction) {
            $push('faction', $faction['key']);
        }
        foreach ($submission['units'] as $unit) {
            $push('unit', $unit['unit']['name']);
        }

        return ['ok' => true, 'results' => $results];
    }

    /**
     * Download sources the client offered, held for a person to accept rather
     * than written. A separate call, because the facts replace what they
     * cover. Answers how many offers are newly held, or null on failure,
     * which the caller shrugs at: the next sweep offers again.
     */
    public static function offerGameDownloadSources(Client $client, string $shortname, array $downloads, string $offeredBy): ?int
    {
        if ($client->role() !== 'service_role') {
            return null;
        }
        try {
            return DownloadOffers::offer($shortname, $downloads, $offeredBy);
        } catch (QueryException $e) {
            report($e);

            return null;
        }
    }

    /** Stats always travel as a JSON object, even an empty one. */
    private static function wireUnit(array $unit): array
    {
        $unit['stats'] = self::asObject($unit['stats']);

        return $unit;
    }

    private static function asObject(mixed $value): object
    {
        return is_object($value) ? $value : (object) $value;
    }

    private static function into(mixed $target): mixed
    {
        return is_object($target) ? ($target->into ?? null) : ($target['into'] ?? null);
    }

    private static function compareInto(string $into, string $other): int
    {
        return Js::compareCodeUnits($into, $other);
    }
}
