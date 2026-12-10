<?php

namespace App\Domain\Moderation;

use App\Domain\Account\Caller;
use App\Domain\Account\Capabilities;
use App\Domain\Account\NotAllowed;
use App\Support\Values;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The account directory behind `/moderation/users` (issue #385). It refuses a
 * non-moderator itself.
 */
final class Accounts
{
    /** Every answer holds at most this many. */
    public const PAGE_SIZE = 50;

    /** Labels for the capability chips. An unknown capability shows as itself. */
    public const CAPABILITY_LABELS = [
        'can_moderate' => 'moderator',
        'can_publish_unreviewed' => 'publishes unreviewed',
        'can_seed_unit_assets' => 'seeds pictures',
        'can_replace_any_asset' => "replaces others' pictures",
    ];

    /**
     * One page of accounts, newest first. An error comes back as a string, so
     * a directory that failed reads as a failure and not as an empty hub.
     *
     * @return array{accounts: list<array{id: string, display_name: string, created_at: string, capabilities: list<string>}>, error: string|null}
     */
    public static function fetch(Caller $session, ?string $search, int $offset): array
    {
        try {
            return ['accounts' => self::page($session, $search, $offset), 'error' => null];
        } catch (NotAllowed|QueryException $e) {
            return ['accounts' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * Fifty accounts, newest first, each with its display name and
     * capabilities. A search matches an exact id or part of a display name,
     * ignoring case.
     *
     * @return list<array{id: string, display_name: string, created_at: string, capabilities: list<string>}>
     *
     * @throws NotAllowed when the session may not moderate
     */
    public static function page(?Caller $session, ?string $search, ?int $offset): array
    {
        if (! Capabilities::isModerator($session)) {
            throw new NotAllowed('The account directory is for moderators.');
        }
        $users = DB::table('auth_user')->get(['id', 'created_at'])->map(fn ($row) => ['id' => $row->id, 'created_at' => (string) $row->created_at])->all();
        $names = DB::table('profile')->pluck('display_name', 'user_id')->all();
        $capabilities = [];
        foreach (DB::table('user_capability')->orderBy('capability')->get() as $row) {
            $capabilities[$row->user_id][] = (string) $row->capability;
        }
        $pattern = $search === null ? null : self::ilike('%'.$search.'%');

        $rows = [];
        foreach ($users as $user) {
            $id = strtolower((string) ($user['id'] ?? ''));
            $name = $names[$id] ?? null;
            if ($search !== null && $id !== $search && ($name === null || preg_match($pattern, $name) !== 1)) {
                continue;
            }
            $rows[] = [
                'id' => $id,
                'display_name' => $name ?? '',
                'created_at' => Values::timestamp(Carbon::parse((string) ($user['created_at'] ?? 'now'))->utc()->format('Y-m-d H:i:s.u')),
                'capabilities' => $capabilities[$id] ?? [],
            ];
        }
        usort($rows, fn (array $a, array $b) => strcmp(Carbon::parse((string) $b['created_at'])->utc()->format('Y-m-d H:i:s.u'), Carbon::parse((string) $a['created_at'])->utc()->format('Y-m-d H:i:s.u')) ?: strcmp($a['id'], $b['id']));

        return array_slice($rows, max($offset ?? 0, 0), self::PAGE_SIZE);
    }

    /** A Postgres `ilike` pattern as a regular expression: `%` any run, `_` one character, `\` escapes. */
    private static function ilike(string $pattern): string
    {
        $out = '';
        $length = mb_strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($pattern, $i, 1);
            if ($char === '\\' && $i + 1 < $length) {
                $out .= preg_quote(mb_substr($pattern, ++$i, 1), '/');
            } elseif ($char === '%') {
                $out .= '.*';
            } elseif ($char === '_') {
                $out .= '.';
            } else {
                $out .= preg_quote($char, '/');
            }
        }

        return '/\A'.$out.'\z/isu';
    }
}
