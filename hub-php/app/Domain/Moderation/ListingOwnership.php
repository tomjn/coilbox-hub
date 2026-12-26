<?php

namespace App\Domain\Moderation;

use App\Domain\Profile\Author;
use App\Domain\Replays\LobbyServerOwnership;
use App\Domain\Skins\SkinOwnership;
use App\Domain\Widgets\WidgetOwnership;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Asking to own something and a moderator's answer, the rules shared by
 * {@see WidgetOwnership}, {@see SkinOwnership} and {@see LobbyServerOwnership}.
 *
 * Any signed in person who does not own it may ask, once at a time. Approving
 * makes the requester the only owner, replacing any owner before. Other open
 * requests stay open for a moderator to decide one by one.
 */
final class ListingOwnership
{
    /** The longest note. */
    public const MAX_NOTE = 2000;

    /**
     * @param  string  $table  what is owned, whose requests are in `<table>_ownership_request`. Never taken from a request.
     * @param  bool  $listing  a widget or skin, which is asked for only while listed and keeps `updated_at`
     */
    public function __construct(private readonly string $table, private readonly bool $listing) {}

    /** Answers `sent`, `already`, `owner` or `notSent`, the keys of each kind's messages. */
    public function request(string $userId, string|int $id, string $note): string
    {
        $note = mb_substr(trim(Text::unixLines($note)), 0, self::MAX_NOTE);
        $name = Author::currentName($userId);

        return DB::transaction(function () use ($userId, $id, $note, $name) {
            // Locked, so two requests sent at once cannot both pass the open check.
            $owned = DB::table($this->table)->where('id', $id)
                ->when($this->listing, fn (Builder $query) => $query->where('state', 'listed'))
                ->lockForUpdate()->first(['owner_user_id']);
            if ($owned === null) {
                return 'notSent';
            }
            if ($owned->owner_user_id === $userId) {
                return 'owner';
            }
            if ($this->asked($userId, $id)) {
                return 'already';
            }
            DB::table($this->requests())->insert([
                $this->table.'_id' => $id,
                'requested_by' => $userId,
                'requested_by_name' => $name,
                'note' => $note !== '' ? $note : null,
                'state' => 'open',
                'created_at' => self::now(),
            ]);

            return 'sent';
        });
    }

    /** Whether this person has an open request for it. */
    public function asked(string $userId, string|int $id): bool
    {
        return $this->open()->where($this->table.'_id', $id)->where('requested_by', $userId)->exists();
    }

    /**
     * A moderator's answer. The caller has checked they are one. Approving
     * moves ownership in the same transaction as the state, so a request never
     * leaves the queue approved without its owner set. Declining changes
     * nothing but the request.
     *
     * @return string|int|null the id of what was asked for, or null when there was no open request with that id
     */
    public function decide(string $moderatorId, int $requestId, bool $approve): string|int|null
    {
        return DB::transaction(function () use ($moderatorId, $requestId, $approve) {
            $request = $this->open()->where('id', $requestId)->lockForUpdate()->first([$this->table.'_id as owned_id', 'requested_by']);
            if ($request === null) {
                return null;
            }
            DB::table($this->requests())->where('id', $requestId)->update([
                'state' => $approve ? 'approved' : 'declined',
                'decided_by' => $moderatorId,
                'decided_at' => self::now(),
            ]);
            if ($approve) {
                DB::table($this->table)->where('id', $request->owned_id)
                    ->update(['owner_user_id' => $request->requested_by] + ($this->listing ? ['updated_at' => self::now()] : []));
            }

            return $request->owned_id;
        });
    }

    private function open(): Builder
    {
        return DB::table($this->requests())->where('state', 'open');
    }

    private function requests(): string
    {
        return $this->table.'_ownership_request';
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }
}
