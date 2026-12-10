<?php

namespace App\Data;

use App\Domain\Account\Capabilities;
use App\Domain\Moderation\Accounts;
use App\Domain\Profile\Author;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The gallery function the hub calls, done in PHP on the local tables (#601),
 * as production's schema defined it on 19 November 2026. The account
 * functions moved to {@see Capabilities}, {@see Accounts} and
 * {@see Author::currentName()} (#994).
 */
final class ItemFunctions
{
    /** Function => roles granted execute. */
    private const GRANTS = [
        'set_item_featured' => ['authenticated'],
    ];

    private const WRITES = ['set_item_featured'];

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public static function handles(string $function): bool
    {
        return isset(self::GRANTS[$function]);
    }

    public static function writes(string $function): bool
    {
        return in_array($function, self::WRITES, true);
    }

    /** @param array<string, mixed> $args */
    public static function call(Client $client, string $function, array $args): mixed
    {
        $caller = new Caller($client);
        if (! in_array($caller->role(), self::GRANTS[$function], true)) {
            throw new LocalException('permission denied for function '.$function, 401, '42501');
        }

        try {
            return match ($function) {
                'set_item_featured' => self::feature($caller, (string) ($args['item_id'] ?? ''), (bool) ($args['featured'] ?? false)),
            };
        } catch (QueryException $e) {
            throw new LocalException($e->getMessage(), 503, null);
        }
    }

    /**
     * `public.set_item_featured(item_id, featured)`: a moderator puts a live
     * item at the top of the gallery, or takes any item off it. True when a
     * row changed.
     */
    private static function feature(Caller $caller, string $itemId, bool $featured): bool
    {
        if (! $caller->isModerator()) {
            throw new LocalException('featuring a gallery item needs can_moderate', 403, '42501');
        }
        if (preg_match(self::UUID, $itemId) !== 1) {
            throw new LocalException('invalid input syntax for type uuid: "'.$itemId.'"', 400, '22P02');
        }
        $definer = $caller->definer();

        return DB::transaction(function () use ($definer, $itemId, $featured) {
            $query = DB::table('item')->where('id', strtolower($itemId));
            if ($featured) {
                $query->whereNull('deleted_at');
            }
            $targets = array_map(fn ($row) => (array) $row, $query->lockForUpdate()->get()->all());
            $now = Values::now();
            $values = $featured ? ['featured_at' => $now, 'featured_by' => $definer->userId()] : ['featured_at' => null, 'featured_by' => null];

            return Writes::update($definer, 'item', $targets, $values, $now) !== [];
        });
    }
}
