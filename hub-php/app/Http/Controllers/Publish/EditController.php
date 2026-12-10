<?php

namespace App\Http\Controllers\Publish;

use App\Auth\HubSession;
use App\Domain\Gallery\ItemPage;
use App\Domain\Gallery\ItemRefused;
use App\Domain\Gallery\Items;
use App\Domain\Gallery\ItemWrites;
use App\Domain\Moderation\Access;
use App\Domain\Points\CommunityPoints;
use App\Http\Controllers\Controller;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * `/item/<id>/edit` and its two actions, from `app/item/[id]/edit` in the
 * Next app.
 *
 * Editing covers the words around an item, not the item. A changed payload is
 * a republish, so a link people already have keeps meaning what it meant.
 * {@see ItemWrites} changes only the words and whether it is withdrawn.
 */
class EditController extends Controller
{
    public function show(string $id): Response|RedirectResponse
    {
        $client = HubSession::client();
        $userId = HubSession::userId();
        if ($client === null || $userId === null) {
            // Back to this form once signed in.
            return redirect('/sign-in?next='.rawurlencode('/item/'.$id.'/edit'));
        }

        // An author sees their own withdrawn items, which is what makes
        // withdrawing reversible.
        try {
            $item = Items::first(Items::visibleTo($userId, false)->where('item.id', $id)
                ->select(['item.id', 'item.title', 'item.description', 'item.tags', 'item.author_id', 'item.deleted_at']));
        } catch (QueryException) {
            $item = null;
        }
        // Saving checks who may change the item regardless. This only avoids
        // a form that would refuse to save.
        if ($item === null || $item['author_id'] !== $userId) {
            return response()->view('gallery.item-not-found', ['title' => 'Page not found', 'id' => $id], 404);
        }

        // The public cached read, so a withdrawn item gets a plain title.
        $shared = ItemPage::public($id);

        return response()->view('publish.edit', [
            'title' => (session('edit.problems') ? 'Error: ' : '').($shared !== null ? 'Edit '.$shared['item']['title'] : 'Edit item'),
            'item' => $item,
            'withdrawn' => ($item['deleted_at'] ?? null) !== null,
        ]);
    }

    public function save(Request $request, string $id): RedirectResponse
    {
        $title = trim((string) $request->input('title', ''));
        // What was typed comes back with an error, so nothing is lost.
        $fail = fn (array $problems) => redirect('/item/'.$id.'/edit')->with('edit', [
            'problems' => $problems,
            'values' => [
                'title' => (string) $request->input('title', ''),
                'description' => (string) $request->input('description', ''),
                'tags' => (string) $request->input('tags', ''),
            ],
        ]);
        if ($title === '') {
            return $fail(['title' => 'Give it a title so people know what it is.']);
        }
        $client = HubSession::client();
        $userId = HubSession::userId();
        if ($client === null || $userId === null) {
            return redirect('/sign-in?next='.rawurlencode('/item/'.$id.'/edit'));
        }

        try {
            $saved = ItemWrites::update($id, $userId, Access::isModerator($client), [
                'title' => $title,
                'description' => trim((string) $request->input('description', '')),
                'tags' => self::tags((string) $request->input('tags', '')),
            ]);
        } catch (ItemRefused|QueryException $e) {
            report($e);

            return $fail(['form' => 'Your changes could not be saved. Try again.']);
        }
        // Nothing changed when the item is gone or not theirs.
        if ($saved === null) {
            return $fail(['form' => 'Your changes could not be saved. Try again.']);
        }

        // The author lands on the item a moment later and has to see what
        // they just wrote.
        HubCache::invalidate([HubCache::item($id), HubCache::ITEMS]);

        // A withdrawn item's public page says nothing found, so its author goes to the withdrawn page.
        $withdrawn = $saved['deleted_at'] !== null;

        return redirect($withdrawn ? '/item/'.$id.'/withdrawn' : '/item/'.$id)->with('itemSaved', true);
    }

    /**
     * Withdrawal is the soft delete. The item stops being served and stops
     * appearing, a moderator can still see what was there, and its author can
     * put it back.
     */
    public function withdraw(Request $request, string $id): RedirectResponse
    {
        $withdrawn = $request->input('withdrawn') === 'true';
        $client = HubSession::client();
        $userId = HubSession::userId();
        if ($client !== null && $userId !== null) {
            try {
                $changed = ItemWrites::update($id, $userId, Access::isModerator($client), [
                    'deleted_at' => $withdrawn ? now()->utc()->format('Y-m-d\TH:i:s.v\Z') : null,
                ]);
            } catch (QueryException $e) {
                report($e);
                // The write may have landed before the error.
                HubCache::invalidate([HubCache::item($id), HubCache::ITEMS]);

                // Landing on the withdrawn page would say it worked.
                return redirect('/item/'.$id.'/edit')->with('edit', [
                    'problems' => ['form' => $withdrawn ? 'It could not be withdrawn. Try again.' : 'It could not be put back. Try again.'],
                ]);
            }
            // Nothing changes for somebody else's item, and nothing is said.
            if ($changed !== null) {
                try {
                    $this->settlePoints($id, $withdrawn);
                } catch (QueryException $e) {
                    report($e);
                }
            }
        }

        HubCache::invalidate([HubCache::item($id), HubCache::ITEMS]);

        // The public page says nothing found for a withdrawn item, to its author too.
        return redirect($withdrawn ? '/item/'.$id.'/withdrawn' : '/item/'.$id);
    }

    /** The item's points follow whether it is live. The author is read back because a restore is the author's, not a moderator's. */
    private function settlePoints(string $id, bool $withdrawn): void
    {
        if ($withdrawn) {
            CommunityPoints::revoke(CommunityPoints::ITEM, $id);

            return;
        }
        CommunityPoints::award(DB::table('item')->where('id', $id)->value('author_id'), CommunityPoints::ITEM, $id);
    }

    /** @return list<string> Lower case, trimmed, no blanks, at most eight. */
    public static function tags(string $typed): array
    {
        $tags = array_values(array_filter(array_map(fn ($tag) => mb_strtolower(trim($tag)), explode(',', $typed)), fn ($tag) => $tag !== ''));

        return array_slice($tags, 0, 8);
    }
}
