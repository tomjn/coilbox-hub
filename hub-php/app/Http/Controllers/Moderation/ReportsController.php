<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\Meters;
use App\Domain\Moderation\ReportQueue;
use App\Domain\Moderation\Waiting;
use App\Domain\Points\CommunityPoints;
use App\Domain\Replays\ReplayModeration;
use App\Supabase\Local\ItemStore;
use App\Supabase\SupabaseException;
use App\Support\HubCache;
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
                $changed = $supabase->from('item')->update(['deleted_at' => $now])->eq('id', $itemId)->select('id')->get();
                if ($changed !== []) {
                    CommunityPoints::revoke(CommunityPoints::ITEM, $itemId);
                }
            } catch (SupabaseException $e) {
                report($e);

                return redirect('/moderation')->with('reportsState', ['ok' => false, 'message' => self::NOT_SAVED]);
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
            $withdraw => ['ok' => true, 'message' => "Withdrew {$what} and closed {$closed}."],
            $outcome === 'upheld' => ['ok' => true, 'message' => "Upheld {$closed} on {$what}."],
            // A dismissal changed nothing but the reports, so it can be put back.
            default => ['ok' => true, 'message' => "Dismissed {$closed} on {$what}.", 'undo' => array_column($handled, 'id')],
        });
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
            Waiting::forget();
            $reopened = $supabase->from('report')->update(['handled_at' => null, 'handled_by' => null, 'outcome' => null])
                ->in('id', $ids)->eq('outcome', 'dismissed')->select('id')->get();
        } catch (SupabaseException $e) {
            report($e);

            return redirect('/moderation')->with('reportsState', ['ok' => false, 'message' => self::NOT_SAVED]);
        }

        return redirect('/moderation')->with('reportsState', match (true) {
            $reopened === [] => ['ok' => false, 'message' => 'Nothing went back in the queue. Another moderator may have decided those reports since.'],
            count($reopened) < count($ids) => ['ok' => true, 'message' => 'Put '.ReportQueue::count(count($reopened)).' back in the queue. The rest have been decided since.'],
            default => ['ok' => true, 'message' => 'Put the reports back in the queue.'],
        });
    }
}
