<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\ItemRestore;
use App\Domain\Moderation\Meters;
use App\Domain\Moderation\ReportQueue;
use App\Domain\Moderation\Waiting;
use App\Domain\Points\CommunityPoints;
use App\Domain\Replays\ReplayModeration;
use App\Supabase\Local\ItemStore;
use App\Supabase\SupabaseException;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * `/moderation`, the report queue and what is featured, from
 * `app/moderation/page.tsx` and `actOnReport` in `app/moderation/actions.ts`.
 */
class ReportsController extends ModerationController
{
    private const NOT_SAVED = 'The hub could not save that. Try again in a few minutes.';

    public function index(): View|RedirectResponse
    {
        $supabase = Access::moderatorClient();
        if ($supabase === null) {
            return Access::refuse('/moderation');
        }

        // Supabase's copy of the table has no replay_id (#671).
        $replayColumn = ItemStore::state() === 'mariadb' ? ',replay_id' : '';
        try {
            $reports = $supabase->from('report')
                ->select('id,item_id,map_id,kind,reason,created_at,reporter_id'.$replayColumn.',item(id,title,kind,deleted_at,author_name),map(slug,map_name,display_name,map_version)')
                ->is('handled_at', null)->order('created_at', ascending: false)->limit(100)->get();
        } catch (SupabaseException) {
            $reports = [];
        }
        $replays = ReplayModeration::reported(array_values(array_filter(array_column($reports, 'replay_id'))));
        // Who reported, so a moderator can tell one person reporting twice from two people.
        $reporterIds = array_values(array_unique(array_filter(array_column($reports, 'reporter_id'))));
        try {
            $reporters = $reporterIds === [] ? [] : array_column($supabase->from('profile')->select('user_id,display_name')->in('user_id', $reporterIds)->get(), 'display_name', 'user_id');
        } catch (SupabaseException) {
            $reporters = [];
        }
        // Featuring happens on an item's own page. This is the way back to one.
        try {
            $featured = $supabase->from('item')->select('id,title,featured_at')
                ->not('featured_at', 'is', 'null')->order('featured_at', ascending: false)->get();
        } catch (SupabaseException) {
            $featured = [];
        }

        return view('moderation.reports', ['groups' => ReportQueue::group($reports), 'replays' => $replays, 'reporters' => $reporters, 'featured' => $featured]);
    }

    /**
     * Withdrawing and marking handled are one action, because a report left
     * open after acting on it only gets read again. A map report carries no
     * item, so marking it handled is all there is to do. Every report on the
     * same thing is closed together, as `report_id[]`.
     */
    public function act(Request $request): RedirectResponse
    {
        // Row level security refuses a stranger too. This refuses them before
        // any write is sent, as every other moderation action does.
        $supabase = Access::moderatorClient();
        $userId = HubSession::userId();
        if ($supabase === null || $userId === null) {
            return $this->back('/moderation');
        }
        $ids = ReportQueue::ids($request->input('report_id'));
        $itemId = (string) $request->input('item_id', '');
        $title = trim((string) $request->input('title', ''));
        $now = Meters::iso(new \DateTimeImmutable);
        $withdraw = $itemId !== '' && $request->input('withdraw') === 'true';
        if ($ids === []) {
            return redirect('/moderation');
        }

        if ($withdraw) {
            try {
                // Only a live item, so a stale form cannot restamp an item somebody withdrew already.
                // Putting an item back finds a moderator's withdrawal by this exact instant.
                $changed = $supabase->from('item')->update(['deleted_at' => $now])->eq('id', $itemId)->is('deleted_at', null)->select('id')->get();
                if ($changed !== []) {
                    CommunityPoints::revoke(CommunityPoints::ITEM, $itemId);
                }
            } catch (SupabaseException $e) {
                report($e);

                return redirect('/moderation')->with('reportsState', ['ok' => false, 'message' => self::NOT_SAVED]);
            }
            // Nothing was withdrawn here, so nothing was upheld either. The reports stay open to dismiss.
            if ($changed === []) {
                HubCache::invalidate([HubCache::item($itemId), HubCache::ITEMS]);

                return redirect('/moderation')->with('reportsState', ['ok' => false, 'message' => 'Nothing changed. That item was already withdrawn or no longer exists, so its reports are still open.']);
            }
        }
        // Withdrawing is upholding. Anything but an explicit upheld is a dismissal.
        $outcome = $withdraw || $request->input('outcome') === 'upheld' ? 'upheld' : 'dismissed';
        try {
            // Open reports only, so a stale page cannot overwrite a decision already made.
            $handled = $supabase->from('report')->update(['handled_at' => $now, 'handled_by' => $userId, 'outcome' => $outcome])
                ->in('id', $ids)->is('handled_at', null)->select('id,reporter_id')->get();
            foreach ($outcome === 'upheld' ? $handled : [] as $row) {
                // A moderator does not earn points for upholding their own report.
                if ($row['reporter_id'] !== $userId) {
                    CommunityPoints::award($row['reporter_id'], CommunityPoints::REPORT, (string) $row['id']);
                }
            }
        } catch (SupabaseException $e) {
            report($e);
            $handled = null;
        }
        Waiting::forget();
        // A withdrawn item is held, and so is every listing it was on.
        if ($itemId !== '') {
            HubCache::invalidate([HubCache::item($itemId), HubCache::ITEMS]);
        }

        if ($handled === null) {
            return redirect('/moderation')->with('reportsState', ['ok' => false, 'message' => $withdraw
                ? 'The item is withdrawn, but its reports could not be closed. Dismiss them to clear the queue.'
                : self::NOT_SAVED]);
        }
        if ($handled === [] && ! $withdraw) {
            return redirect('/moderation')->with('reportsState', ['ok' => false, 'message' => 'Those reports were already decided, so nothing changed. Another moderator may have got there first.']);
        }
        $what = $title === '' ? 'it' : $title;
        $closed = ReportQueue::count(count($handled));

        return redirect('/moderation')->with('reportsState', match (true) {
            $withdraw && $handled === [] => ['ok' => true, 'message' => "Withdrew {$what}. Its reports had already been decided."],
            // A moderator's withdrawal can be put back while its reports are what mark it as theirs.
            $withdraw => ['ok' => true, 'message' => "Withdrew {$what} and closed {$closed}.", 'undoWithdraw' => $itemId, 'undoTitle' => $title],
            $outcome === 'upheld' => ['ok' => true, 'message' => "Upheld {$closed} on {$what}."],
            // A dismissal changed nothing but the reports, so it can be put back.
            default => ['ok' => true, 'message' => "Dismissed {$closed} on {$what}.", 'undo' => array_column($handled, 'id')],
        });
    }

    /**
     * Put back an item a moderator withdrew (#782), from the queue's undo or
     * the item's withdrawn page. A non-moderator is refused with a 403, or
     * sent to enter a code or enrol if that is what stands in the way.
     */
    public function restore(Request $request): RedirectResponse
    {
        $supabase = Access::moderatorClient();
        if ($supabase === null) {
            $access = Access::capabilityAccess('can_moderate');
            abort_if(! in_array($access, ['verify', 'enrol'], true), 403);

            return Access::refuse('/moderation');
        }
        $itemId = trim((string) $request->input('item_id', ''));
        abort_if($itemId === '', 422);
        $title = trim((string) $request->input('title', ''));
        $what = $title === '' ? 'the item' : $title;
        $fromQueue = $request->input('from') === 'queue';
        // From the item's page, land on a page that shows the message: the item's own page when it
        // is live, its withdrawn page when it still is not, the queue when the item is gone.
        $done = fn (bool $ok, string $message, string $page) => $fromQueue || $page === 'queue'
            ? redirect('/moderation')->with('reportsState', ['ok' => $ok, 'message' => $message])
            : redirect('/item/'.$itemId.($page === 'withdrawn' ? '/withdrawn' : ''))->with('featureState', ['ok' => $ok, 'message' => $message]);

        try {
            $result = ItemRestore::restore($supabase, $itemId);
        } catch (SupabaseException|QueryException $e) {
            report($e);
            HubCache::invalidate([HubCache::item($itemId), HubCache::ITEMS]);

            return $done(false, self::NOT_SAVED, 'withdrawn');
        }

        return match ($result) {
            'restored' => $done(true, "Put {$what} back in the gallery. Its reports are open again.", 'item'),
            'no_report' => $done(false, "This can't be put back here because no report was upheld when it was withdrawn. If the author withdrew it, they can put it back from the edit page.", 'withdrawn'),
            'live' => $done(false, 'Nothing changed. The item is not withdrawn, or another moderator got there first.', 'item'),
            default => $done(false, 'That item no longer exists.', 'queue'),
        };
    }

    /**
     * Undo a dismissal: the reports go back in the queue. Only dismissed
     * reports move, because an upheld one has awarded points and may have
     * withdrawn an item.
     */
    public function reopen(Request $request): RedirectResponse
    {
        $supabase = Access::moderatorClient();
        $ids = ReportQueue::ids($request->input('report_id'));
        if ($supabase === null || $ids === []) {
            return $this->back('/moderation');
        }
        try {
            $reopened = $supabase->from('report')->update(['handled_at' => null, 'handled_by' => null, 'outcome' => null])
                ->in('id', $ids)->eq('outcome', 'dismissed')->select('id')->get();
        } catch (SupabaseException $e) {
            report($e);

            return redirect('/moderation')->with('reportsState', ['ok' => false, 'message' => self::NOT_SAVED]);
        }
        Waiting::forget();

        return redirect('/moderation')->with('reportsState', match (true) {
            $reopened === [] => ['ok' => false, 'message' => 'Nothing went back in the queue. Another moderator may have decided those reports since.'],
            count($reopened) < count($ids) => ['ok' => true, 'message' => 'Put '.ReportQueue::count(count($reopened)).' back in the queue. The rest have been decided since.'],
            default => ['ok' => true, 'message' => 'Put the reports back in the queue.'],
        });
    }
}
