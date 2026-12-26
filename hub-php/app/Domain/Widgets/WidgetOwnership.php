<?php

namespace App\Domain\Widgets;

use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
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
        'notSaved' => 'The request could not be sent. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /** The longest note, the same as a map request's. */
    public const MAX_NOTE = 2000;

    /** Answers which of {@see MESSAGES} to show. */
    public static function request(string $userId, string $widgetId, string $note): string
    {
        $note = mb_substr(trim(Text::unixLines($note)), 0, self::MAX_NOTE);
        $name = DB::table('profile')->where('user_id', $userId)->value('display_name');

        return DB::transaction(function () use ($userId, $widgetId, $note, $name) {
            // Locked, so two requests sent at once cannot both pass the open check.
            $widget = DB::table('widget')->where('id', $widgetId)->where('state', 'listed')->lockForUpdate()->first(['owner_user_id']);
            if ($widget === null) {
                return 'notSent';
            }
            if ($widget->owner_user_id === $userId) {
                return 'owner';
            }
            if (self::open()->where('widget_id', $widgetId)->where('requested_by', $userId)->exists()) {
                return 'already';
            }
            DB::table('widget_ownership_request')->insert([
                'widget_id' => $widgetId,
                'requested_by' => $userId,
                'requested_by_name' => is_string($name) && $name !== '' ? $name : 'Unknown',
                'note' => $note !== '' ? $note : null,
                'state' => 'open',
                'created_at' => self::now(),
            ]);

            return 'sent';
        });
    }

    /** Whether this person has an open request for the widget. */
    public static function asked(string $userId, string $widgetId): bool
    {
        return self::open()->where('widget_id', $widgetId)->where('requested_by', $userId)->exists();
    }

    /**
     * The requests in one state, or in any of several states, for listed
     * widgets, oldest first, for the ownership page. With `$latest` it gives
     * the newest `$latest` decided requests instead, for any widget.
     *
     * @return list<array{id: int, widget_id: string, title: string, listed: bool, owner_user_id: ?string, requested_by: string, requested_by_name: string, note: ?string, state: string, created_at: string, decided_by: ?string, decided_at: ?string}>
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
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'widget_id' => (string) $r->widget_id,
                'title' => (string) $r->title,
                'listed' => $r->widget_state === 'listed',
                'owner_user_id' => $r->owner_user_id === null ? null : (string) $r->owner_user_id,
                'requested_by' => (string) $r->requested_by,
                'requested_by_name' => (string) $r->requested_by_name,
                'note' => $r->note,
                'state' => (string) $r->state,
                'created_at' => CarbonImmutable::parse((string) $r->created_at, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z'),
                'decided_by' => $r->decided_by === null ? null : (string) $r->decided_by,
                'decided_at' => $r->decided_at === null ? null : CarbonImmutable::parse((string) $r->decided_at, 'UTC')->utc()->format('Y-m-d\TH:i:s.u\Z'),
            ])->all();
    }

    /**
     * A moderator's answer. The caller has checked they are one. Approving
     * moves ownership in the same transaction as the state, so a request never
     * leaves the queue approved without its owner set. False when there was no
     * open request with that id.
     */
    public static function decide(string $moderatorId, int $id, bool $approve): bool
    {
        return DB::transaction(function () use ($moderatorId, $id, $approve) {
            $request = self::open()->where('id', $id)->lockForUpdate()->first(['widget_id', 'requested_by']);
            if ($request === null) {
                return false;
            }
            DB::table('widget_ownership_request')->where('id', $id)->update([
                'state' => $approve ? 'approved' : 'declined',
                'decided_by' => $moderatorId,
                'decided_at' => self::now(),
            ]);
            if ($approve) {
                DB::table('widget')->where('id', $request->widget_id)
                    ->update(['owner_user_id' => $request->requested_by, 'updated_at' => self::now()]);
            }

            return true;
        });
    }

    private static function open(): Builder
    {
        return DB::table('widget_ownership_request')->where('state', 'open');
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }
}
