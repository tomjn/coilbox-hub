<?php

namespace App\Domain\Games;

use App\Data\Values;
use App\Domain\Account\NotAllowed;
use Illuminate\Support\Facades\DB;

/**
 * Download sources Coilbox offers for a game, held until the game's owner or
 * a moderator decides (#408). These were the Postgres functions
 * `offer_game_download_sources` and `decide_game_download_offer` until #994.
 */
final class DownloadOffers
{
    /**
     * Sources a client offered, held for the owner. A source the game already
     * lists, or one already waiting, is skipped, and one the table refuses is
     * dropped. Answers how many are newly held.
     *
     * @param  list<array<string, mixed>>  $sources
     */
    public static function offer(string $shortname, array $sources, string $offeredBy): int
    {
        return DB::transaction(function () use ($shortname, $sources, $offeredBy) {
            $gameId = DB::table('game')->where('shortname', $shortname)->value('id');
            if ($gameId === null) {
                return 0;
            }
            $now = Values::now();
            $held = 0;
            foreach ($sources as $entry) {
                $kind = self::text($entry, 'kind');
                $value = self::text($entry, 'value');
                $listed = DB::table('game_download_source')->where('game_id', $gameId)->where('kind', $kind)->where('value', $value)->exists();
                if ($listed) {
                    continue;
                }
                try {
                    $row = [
                        'game_id' => $gameId, 'kind' => $kind, 'value' => $value, 'asset' => self::text($entry, 'asset'),
                        'filename' => self::text($entry, 'filename'), 'offered_by' => $offeredBy, 'state' => 'held',
                        'decided_at' => null, 'created_at' => $now,
                    ];
                    FactRows::check('game_download_offer', $row);
                    $waiting = DB::table('game_download_offer')->where('game_id', $gameId)->where('kind', $kind)
                        ->where('value', $value)->where('state', 'held')->lockForUpdate()->exists();
                    if (! $waiting) {
                        DB::table('game_download_offer')->insert($row);
                        $held++;
                    }
                } catch (Refused) {
                    // A source the table refuses is dropped, as Postgres did.
                }
            }

            return $held;
        });
    }

    /**
     * The game's owner or a moderator accepts or declines a held offer.
     * Accepting adds the source at the end of the game's list. False when the
     * offer is gone or already decided.
     *
     * @throws NotAllowed when the account neither owns the game nor moderates
     */
    public static function decide(?string $userId, bool $moderator, int $offerId, bool $accept): bool
    {
        if ($userId === null) {
            throw new NotAllowed('Sign in to decide a download offer.');
        }

        return DB::transaction(function () use ($userId, $moderator, $offerId, $accept) {
            $offer = DB::table('game_download_offer')->where('id', $offerId)->where('state', 'held')->lockForUpdate()->first();
            if ($offer === null) {
                return false;
            }
            $owner = DB::table('game')->where('id', $offer->game_id)->where('owner_user_id', $userId)->exists();
            if (! $owner && ! $moderator) {
                throw new NotAllowed("Only the game's owner or a moderator decides a download offer.");
            }
            if ($accept) {
                $listed = DB::table('game_download_source')->where('game_id', $offer->game_id)
                    ->where('kind', $offer->kind)->where('value', $offer->value)->exists();
                if (! $listed) {
                    $last = DB::table('game_download_source')->where('game_id', $offer->game_id)->max('sort_order');
                    DB::table('game_download_source')->insert([
                        'game_id' => $offer->game_id, 'kind' => $offer->kind, 'value' => $offer->value,
                        'asset' => $offer->asset, 'filename' => $offer->filename,
                        'sort_order' => $last === null ? 0 : (int) $last + 1,
                    ]);
                }
            }
            DB::table('game_download_offer')->where('id', $offer->id)->update([
                'state' => $accept ? 'accepted' : 'declined', 'decided_by' => $userId, 'decided_at' => Values::now(),
            ]);

            return true;
        });
    }

    /** A member as text, as Postgres's `->>` gives it: null when absent or JSON null. */
    private static function text(mixed $entry, string $key): ?string
    {
        $value = is_array($entry) || is_object($entry) ? ((array) $entry)[$key] ?? null : null;

        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => $value,
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }
}
