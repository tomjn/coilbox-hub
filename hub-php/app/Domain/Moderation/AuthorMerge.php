<?php

namespace App\Domain\Moderation;

use App\Data\Client;
use App\Data\Tables;
use App\Data\Values;
use App\Domain\Account\Capabilities;
use App\Domain\Games\Stored;
use App\Domain\Maps\AuthorNames;
use App\Domain\Maps\Refused;
use App\Support\TextOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Saying that several author keys are one person, `lib/maps/authorMerge.ts`
 * (issues #193 and #442).
 *
 * `public.author_key` folds case and clan tags. What no rule can know is that
 * `bherith` is a typo or that `original from Beherith` is Beherith, and
 * `public.author_alias` records that judgement. An alias resolves once and
 * stops, and `merge_author_keys` keeps it that way.
 */
final class AuthorMerge
{
    /** How many keys the list shows, busiest first. */
    public const PAGE_SIZE = 200;

    /** A ceiling on recorded merges, which grow at the speed of a person. */
    public const ALIAS_PAGE_SIZE = 500;

    public const OUTCOMES = ['merged', 'chained', 'refused'];

    /**
     * The busiest keys first, the key breaking ties so the order is stable.
     *
     * @return list<array{key: string, name: string, maps: int}>
     */
    public static function counts(?string $search = null, int $limit = self::PAGE_SIZE): array
    {
        try {
            return AuthorNames::mapCounts(self::searchPattern($search), null, $limit);
        } catch (QueryException) {
            return [];
        }
    }

    /** An `ilike` pattern for a search anywhere in a key, or null for none. */
    public static function searchPattern(?string $search): ?string
    {
        $trimmed = trim($search ?? '');

        return $trimmed === '' ? null : MapModeration::containsPattern($trimmed);
    }

    /**
     * The ticked keys out of the URL, once each, in order, without blanks.
     *
     * @return list<string>
     */
    public static function selectedKeys(mixed $value): array
    {
        $values = is_array($value) ? $value : ($value === null ? [] : [$value]);
        $values = array_filter($values, fn ($key) => is_string($key) && trim($key) !== '');

        return array_values(array_unique($values));
    }

    /**
     * The authors behind the ticked keys, in ticked order. A key merged away
     * since the list was drawn is left out.
     *
     * @param  list<string>  $keys
     * @return list<array{key: string, name: string, maps: int}>
     */
    public static function authors(array $keys): array
    {
        try {
            $found = array_column(AuthorNames::mapCounts(null, $keys, max(count($keys), 1)), null, 'key');
        } catch (QueryException) {
            return [];
        }

        return array_values(array_filter(array_map(fn (string $key) => $found[$key] ?? null, $keys)));
    }

    /**
     * @param  list<string>  $keys
     * @return list<array{key: string, raw: string, credits: int}>
     */
    public static function spellings(array $keys): array
    {
        try {
            return AuthorNames::spellings($keys);
        } catch (QueryException) {
            return [];
        }
    }

    /**
     * Each spelling once, the most credited first. The same spelling can sit
     * under two keys, so credits are added before ordering.
     *
     * @param  list<array{raw: string, credits: int}>  $spellings
     * @return list<string>
     */
    public static function nameChoices(array $spellings): array
    {
        $credits = [];
        foreach ($spellings as $spelling) {
            $credits[$spelling['raw']] = ($credits[$spelling['raw']] ?? 0) + $spelling['credits'];
        }
        $pairs = [];
        foreach ($credits as $raw => $count) {
            $pairs[] = [(string) $raw, $count];
        }
        usort($pairs, fn ($a, $b) => $b[1] <=> $a[1] ?: strcmp($a[0], $b[0]));

        return array_column($pairs, 0);
    }

    /**
     * Mark every alias whose target is itself merged, which breaks the one hop rule.
     *
     * @param  list<array{from_key: string, to_key: string, note: string|null, set_at: string}>  $rows
     * @return list<array{fromKey: string, toKey: string, note: string|null, setAt: string, chained: bool}>
     */
    public static function markChains(array $rows): array
    {
        $merged = array_flip(array_column($rows, 'from_key'));

        return array_map(fn (array $row) => [
            'fromKey' => $row['from_key'],
            'toKey' => $row['to_key'],
            'note' => $row['note'],
            'setAt' => $row['set_at'],
            'chained' => isset($merged[$row['to_key']]),
        ], $rows);
    }

    /**
     * Recorded merges grouped under the person they point at, targets in order.
     *
     * @param  list<array<string, mixed>>  $aliases
     * @return array<string, list<array<string, mixed>>>
     */
    public static function byTarget(array $aliases): array
    {
        usort($aliases, fn ($a, $b) => strcmp($a['toKey'], $b['toKey']));
        $grouped = [];
        foreach ($aliases as $alias) {
            $grouped[$alias['toKey']][] = $alias;
        }

        return $grouped;
    }

    /**
     * Recorded merges, by the key merged away. Anybody may read them.
     *
     * @return list<array<string, mixed>>
     */
    public static function aliases(int $limit = self::ALIAS_PAGE_SIZE): array
    {
        try {
            $rows = TextOrder::orderBy(DB::table('author_alias'), 'from_key')->limit($limit)->get(['from_key', 'to_key', 'note', 'set_at'])
                ->map(fn (object $row) => Stored::row($row, times: ['set_at']))->all();
        } catch (QueryException) {
            $rows = [];
        }

        return self::markChains($rows);
    }

    /**
     * Merge every key into `$into`, naming the person if a name is given, in
     * one transaction. Every given key is filed under `$into`, aliases that
     * pointed at them move with them, and the shown name is set. `refused`
     * when there is nothing to do, `chained` when `$into` is itself an alias.
     * Only a session that may moderate may merge.
     *
     * @param  list<string>  $keys
     */
    public static function merge(?Client $session, string $into, array $keys, string $name, string $note): string
    {
        if (! Capabilities::isModerator($session)) {
            return 'refused';
        }
        $into = Tables::btrim($into);
        $name = Tables::btrim(trim($name));
        $name = $name === '' ? null : $name;
        $note = Tables::btrim(trim($note));
        $note = $note === '' ? null : $note;
        if ($into === '') {
            return 'refused';
        }
        $keys = array_values(array_map('strval', array_filter($keys, fn ($key) => $key !== null)));

        try {
            return DB::transaction(function () use ($into, $keys, $name, $note) {
                if (DB::table('author_alias')->where('from_key', $into)->exists()) {
                    return 'chained';
                }
                $from = array_values(array_unique(array_filter(
                    array_map(Tables::btrim(...), $keys),
                    fn (string $key) => $key !== '' && $key !== $into,
                )));
                if ($from === [] && $name === null) {
                    return 'refused';
                }
                $now = Values::now();
                if ($from !== []) {
                    DB::table('author_alias')->whereIn('to_key', $from)->update(['to_key' => $into]);
                }
                foreach ($from as $key) {
                    $row = ['from_key' => $key, 'to_key' => $into, 'note' => $note, 'set_at' => $now];
                    if (($violation = self::aliasViolation($row)) !== null) {
                        throw new Refused('new row for relation "author_alias" violates check constraint "'.$violation.'"');
                    }
                    if (DB::table('author_alias')->where('from_key', $key)->exists()) {
                        DB::table('author_alias')->where('from_key', $key)->update(['to_key' => $into, 'note' => $note, 'set_at' => $now]);
                    } else {
                        DB::table('author_alias')->insert($row);
                    }
                }
                if ($name !== null) {
                    $row = ['key' => $into, 'name' => $name, 'set_at' => $now];
                    if (($violation = Tables::violation('author_name', $row)) !== null) {
                        throw new Refused($violation->getMessage());
                    }
                    DB::table('author_name')->updateOrInsert(['key' => $into], ['name' => $name, 'set_at' => $now]);
                }
                AuthorNames::storeCrediting([$into, ...$from]);

                return 'merged';
            });
        } catch (QueryException|Refused $e) {
            report($e);

            return 'refused';
        }
    }

    /**
     * The check an alias breaks, by its Postgres name, or null: both keys 1 to
     * 256 characters trimmed, a note of at most 2000 and no key merged into itself.
     *
     * @param  array{from_key: string, to_key: string, note: ?string}  $row
     */
    private static function aliasViolation(array $row): ?string
    {
        foreach (['from_key', 'to_key'] as $column) {
            $length = mb_strlen(Tables::btrim($row[$column]));
            if ($length < 1 || $length > 256) {
                return 'author_alias_'.$column.'_check';
            }
        }
        if ($row['note'] !== null && mb_strlen($row['note']) > 2000) {
            return 'author_alias_note_check';
        }

        return $row['from_key'] === $row['to_key'] ? 'author_alias_not_self_check' : null;
    }

    /**
     * Withdraw a merge. The evidence, `map_author.raw`, was never touched.
     * False when the session may not moderate or the delete failed.
     */
    public static function unmerge(?Client $session, string $fromKey): bool
    {
        if (! Capabilities::isModerator($session)) {
            return false;
        }
        try {
            $toKey = DB::transaction(function () use ($fromKey) {
                $toKey = DB::table('author_alias')->where('from_key', $fromKey)->lockForUpdate()->value('to_key');
                DB::table('author_alias')->where('from_key', $fromKey)->delete();

                return $toKey;
            });
        } catch (QueryException) {
            return false;
        }
        AuthorNames::storeCrediting([$fromKey, ...($toKey === null ? [] : [(string) $toKey])]);

        return true;
    }
}
