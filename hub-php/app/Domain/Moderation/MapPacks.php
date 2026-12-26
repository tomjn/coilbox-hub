<?php

namespace App\Domain\Moderation;

use App\Domain\Account\Caller;
use App\Domain\Account\Capabilities;
use App\Domain\Maps\Packs;
use App\Support\TextOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the map pack moderation pages need (tomjn/coilbox#3206): reading one pack, the writes, the form rules and the
 * words the forms answer with. The listing read is {@see Packs::fetch()}.
 *
 * Anybody may read packs. Only a moderator may change them, so every write
 * takes the visitor's session and refuses one that may not moderate.
 */
final class MapPacks
{
    /** The table's own limits. */
    public const TITLE_MAX = 128;

    public const BLURB_MAX = 2000;

    public const MESSAGES = [
        'featured' => 'Pack featured. Coilbox lists it in the Map packs menu.',
        'unfeatured' => 'Pack no longer featured. Coilbox stops listing it.',
        'saved' => 'Saved.',
        'badText' => 'A pack needs a title of up to 128 characters, and a blurb of up to 2000.',
        'nothingPasted' => 'Paste at least one map name or archive filename, one per line.',
        'removed' => 'Map taken out of the pack.',
        'signedOut' => 'You are signed out. Sign in, then try again.',
        'notAllowed' => 'Only a moderator can change a map pack.',
        'notFound' => 'No pack with that id.',
        'notSaved' => 'That could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /** One pack with its maps, or null when there is none or it could not be read. */
    public static function one(string $id): ?array
    {
        $result = Packs::fetch($id);

        return $result['error'] !== null ? null : ($result['packs'][0] ?? null);
    }

    /**
     * Start a pack with text from {@see readText()}. Its id, or null when the
     * session may not moderate.
     *
     * @param  array{title: string, blurb: string|null}  $text
     *
     * @throws QueryException
     */
    public static function create(?Caller $session, array $text): ?string
    {
        if (! Capabilities::isModerator($session)) {
            return null;
        }
        $id = (string) Str::uuid();
        DB::table('map_pack')->insert(['id' => $id, 'title' => $text['title'], 'blurb' => $text['blurb'], 'created_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

        return $id;
    }

    /**
     * Change a pack's title and blurb, or who featured it and when. `notAllowed`,
     * `notFound` or `changed`.
     *
     * @param  array<string, string|null>  $values  from {@see readText()} or {@see GameDecisions::who()}
     *
     * @throws QueryException
     */
    public static function change(?Caller $session, string $id, array $values): string
    {
        if (! Capabilities::isModerator($session)) {
            return 'notAllowed';
        }

        return DB::transaction(function () use ($id, $values) {
            if (! DB::table('map_pack')->where('id', $id)->lockForUpdate()->exists()) {
                return 'notFound';
            }
            DB::table('map_pack')->where('id', $id)->update(GameDecisions::stored($values));

            return 'changed';
        });
    }

    /**
     * Take one map out of a pack. False when the session may not moderate.
     *
     * @throws QueryException
     */
    public static function removeMap(?Caller $session, string $id, string $mapName): bool
    {
        if (! Capabilities::isModerator($session)) {
            return false;
        }
        DB::table('map_pack_map')->where('pack_id', $id)->where('map_name', $mapName)->delete();

        return true;
    }

    /**
     * Throw a pack away. Its maps go with it, by the table's foreign key.
     * False when the session may not moderate.
     *
     * @throws QueryException
     */
    public static function delete(?Caller $session, string $id): bool
    {
        if (! Capabilities::isModerator($session)) {
            return false;
        }
        DB::table('map_pack')->where('id', $id)->delete();

        return true;
    }

    /**
     * A pasted list as trimmed lines without blanks. Commas are not
     * separators, because map names carry them.
     *
     * @return list<string>
     */
    public static function parsePastedMapNames(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $text)), fn ($line) => $line !== ''));
    }

    /**
     * A title and blurb that would pass the table's checks, or null.
     *
     * @return array{title: string, blurb: string|null}|null
     */
    public static function readText(string $title, string $blurb): ?array
    {
        $title = trim($title);
        // A browser counts a line break as one character and sends it as two.
        $blurb = trim((string) preg_replace('/\r\n?/', "\n", $blurb));
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX || mb_strlen($blurb) > self::BLURB_MAX) {
            return null;
        }

        return ['title' => $title, 'blurb' => $blurb === '' ? null : $blurb];
    }

    /**
     * How many lines matched, and which did not, so those can be fixed and pasted again.
     *
     * @param  list<array{wanted: string, map_name: string|null}>  $results
     */
    public static function addedMessage(array $results): string
    {
        $matched = count(array_filter($results, fn ($r) => $r['map_name'] !== null));
        $missed = array_column(array_filter($results, fn ($r) => $r['map_name'] === null), 'wanted');
        $found = $matched === 1 ? '1 line matched a map.' : "{$matched} lines matched a map.";
        if ($missed === []) {
            return $found.' Maps already in the pack stay where they were.';
        }

        return $found.' No map is called: '.implode(', ', $missed).'.';
    }

    /**
     * Add pasted names to the end of a pack. Refused when the session may not moderate.
     *
     * @param  list<string>  $names
     * @return array{ok: bool, message: string}
     */
    public static function addMaps(?Caller $session, string $id, array $names): array
    {
        if (! Capabilities::isModerator($session)) {
            return ['ok' => false, 'message' => self::MESSAGES['notSaved']];
        }
        try {
            $rows = self::addToPack($id, $names);
        } catch (QueryException $e) {
            report($e);

            return ['ok' => false, 'message' => self::MESSAGES['notSaved']];
        }
        if ($rows === null) {
            // The pack was deleted under the form.
            return ['ok' => false, 'message' => self::MESSAGES['notFound']];
        }

        return ['ok' => true, 'message' => self::addedMessage($rows)];
    }

    /**
     * Each pasted line matched to a map by name or by archive file name,
     * ignoring case, and the matches added at the end of the pack in one
     * transaction. Answers every line with the map it found, or null. Null
     * when the pack does not exist.
     *
     * @param  list<string>  $names
     * @return list<array{wanted: string, map_name: string|null}>|null
     */
    public static function addToPack(string $packId, array $names): ?array
    {
        return DB::transaction(function () use ($packId, $names) {
            $wanted = [];
            foreach ($names as $line) {
                $trimmed = trim($line, ' ');
                if ($trimmed !== '' && ! in_array($trimmed, $wanted, true)) {
                    $wanted[] = $trimmed;
                }
            }
            $maps = DB::table('map')->select('map_name', 'archive_filename')->get()->all();
            $resolved = [];
            foreach ($wanted as $line) {
                $lower = mb_strtolower($line);
                $best = null;
                foreach ($maps as $map) {
                    $exact = mb_strtolower((string) $map->map_name) === $lower;
                    if (! $exact && ($map->archive_filename === null || mb_strtolower((string) $map->archive_filename) !== $lower)) {
                        continue;
                    }
                    if ($best === null || ($exact && ! $best[1])
                        || ($exact === $best[1] && TextOrder::compare((string) $map->map_name, $best[0]) < 0)) {
                        $best = [(string) $map->map_name, $exact];
                    }
                }
                $resolved[] = ['wanted' => $line, 'map_name' => $best[0] ?? null];
            }

            if (! DB::table('map_pack')->where('id', $packId)->lockForUpdate()->exists()) {
                return null;
            }
            $next = DB::table('map_pack_map')->where('pack_id', $packId)->max('position');
            $next = $next === null ? 0 : (int) $next + 1;
            $slot = 0;
            foreach (array_values(array_unique(array_filter(array_column($resolved, 'map_name')))) as $mapName) {
                $position = $next + $slot++;
                if (! DB::table('map_pack_map')->where('pack_id', $packId)->where('map_name', $mapName)->exists()) {
                    DB::table('map_pack_map')->insert(['pack_id' => $packId, 'map_name' => $mapName, 'position' => $position]);
                }
            }

            return $resolved;
        });
    }
}
