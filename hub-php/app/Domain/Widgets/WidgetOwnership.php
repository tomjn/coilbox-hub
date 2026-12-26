<?php

namespace App\Domain\Widgets;

use App\Domain\Games\Stored;
use App\Domain\Moderation\ListingOwnership;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Asking to own a widget listing and a moderator's answer (#713), the widget
 * version of map ownership. Requests sit in `widget_ownership_request` and
 * show on `/moderation/ownership` with every other kind.
 *
 * A listing has no owner until a request is approved, because whoever added
 * it is often not the widget's author. Any signed in person who does not own
 * it may ask, including whoever added it. Approving makes the requester the
 * only owner, replacing any owner before, as approving an author does.
 * Other open requests for the same widget stay open for a moderator to
 * decide one by one.
 */
final class WidgetOwnership
{
    public const MESSAGES = [
        'sent' => 'Request sent. A moderator will look at it.',
        'already' => 'You have already asked for this widget. A moderator will look at it.',
        'owner' => 'You already own this widget.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    public const MAX_NOTE = ListingOwnership::MAX_NOTE;

    /** Answers which of {@see MESSAGES} to show. */
    public static function request(string $userId, string $widgetId, string $note): string
    {
        return self::shared()->request($userId, $widgetId, $note);
    }

    /** Whether this person has an open request for the widget. */
    public static function asked(string $userId, string $widgetId): bool
    {
        return self::shared()->asked($userId, $widgetId);
    }

    /**
     * The requests in one state, or in any of several states, for listed
     * widgets, oldest first, for the ownership page. With `$latest` it gives
     * the newest `$latest` decided requests instead, for any widget.
     *
     * @return list<array{id: int, widget_id: string, title: string, widget_state: string, listed: bool, owner_user_id: ?string, requested_by: string, requested_by_name: string, note: ?string, state: string, created_at: CarbonImmutable, decided_by: ?string, decided_at: ?CarbonImmutable}>
     */
    public static function requests(string|array $state, ?int $latest = null): array
    {
        $query = DB::table('widget_ownership_request as r')->join('widget as w', 'w.id', '=', 'r.widget_id')
            ->whereIn('r.state', (array) $state);
        // The queue lists only widgets still listed. The trail keeps decisions on taken down ones.
        $latest === null
            ? $query->where('w.state', 'listed')->orderBy('r.created_at')->orderBy('r.id')
            : $query->whereNotNull('r.decided_at')->orderByDesc('r.decided_at')->orderByDesc('r.id')->limit($latest);

        return $query
            ->get(['r.id', 'r.widget_id', 'w.title', 'w.state as widget_state', 'w.owner_user_id', 'r.requested_by', 'r.requested_by_name', 'r.note', 'r.state', 'r.created_at', 'r.decided_by', 'r.decided_at'])
            ->map(function (object $row) {
                $request = Stored::row($row, times: ['created_at', 'decided_at']);

                return $request + ['listed' => $request['widget_state'] === 'listed'];
            })->all();
    }

    /**
     * A moderator's answer. The caller has checked they are one. False when
     * there was no open request with that id.
     */
    public static function decide(string $moderatorId, int $id, bool $approve): bool
    {
        return self::shared()->decide($moderatorId, $id, $approve) !== null;
    }

    private static function shared(): ListingOwnership
    {
        return new ListingOwnership('widget', listing: true);
    }
}
