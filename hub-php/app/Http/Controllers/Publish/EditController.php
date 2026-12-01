<?php

namespace App\Http\Controllers\Publish;

use App\Auth\HubSession;
use App\Domain\Gallery\ItemPage;
use App\Domain\Points\CommunityPoints;
use App\Http\Controllers\Controller;
use App\Supabase\Client;
use App\Supabase\SupabaseException;
use App\Support\HubCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `/item/<id>/edit` and its two actions, from `app/item/[id]/edit` in the
 * Next app.
 *
 * Editing covers the words around an item, not the item. A changed payload is
 * a republish, so a link people already have keeps meaning what it meant. The
 * database enforces that with a column level grant.
 */
class EditController extends Controller
{
    public function show(string $id): Response|RedirectResponse
    {
        $supabase = HubSession::client();
        $userId = HubSession::userId();
        if ($supabase === null || $userId === null) {
            // Back to this form once signed in.
            return redirect('/sign-in?next='.rawurlencode('/item/'.$id.'/edit'));
        }

        // The read policy lets an author see their own withdrawn items, which
        // is what makes withdrawing reversible.
        try {
            $item = $supabase->from('item')->select('id,title,description,tags,author_id,deleted_at')->eq('id', $id)->maybeSingle();
        } catch (SupabaseException) {
            $item = null;
        }
        // The update policy checks ownership regardless. This only avoids a
        // form that would refuse to save.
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
        $supabase = HubSession::client();
        if ($supabase === null) {
            return redirect('/sign-in?next='.rawurlencode('/item/'.$id.'/edit'));
        }

        try {
            $saved = $supabase->from('item')->update([
                'title' => $title,
                'description' => trim((string) $request->input('description', '')),
                'tags' => self::tags((string) $request->input('tags', '')),
            ])->eq('id', $id)->select('deleted_at')->get();
        } catch (SupabaseException $e) {
            report($e);

            return $fail(['form' => 'Your changes could not be saved. Try again.']);
        }
        // No row back means the update matched nothing, such as an item that is not theirs.
        if ($saved === []) {
            return $fail(['form' => 'Your changes could not be saved. Try again.']);
        }

        // The author lands on the item a moment later and has to see what
        // they just wrote.
        HubCache::invalidate([HubCache::item($id), HubCache::ITEMS]);

        // A withdrawn item's public page says nothing found, so its author goes to the withdrawn page.
        $withdrawn = ($saved[0]['deleted_at'] ?? null) !== null;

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
        $supabase = HubSession::client();
        if ($supabase !== null) {
            try {
                $changed = $supabase->from('item')
                    ->update(['deleted_at' => $withdrawn ? now()->utc()->format('Y-m-d\TH:i:s.v\Z') : null])
                    ->eq('id', $id)->select('id')->get();
            } catch (SupabaseException $e) {
                report($e);
                // The write may have landed before the error.
                HubCache::invalidate([HubCache::item($id), HubCache::ITEMS]);

                // Landing on the withdrawn page would say it worked.
                return redirect('/item/'.$id.'/edit')->with('edit', [
                    'problems' => ['form' => $withdrawn ? 'It could not be withdrawn. Try again.' : 'It could not be put back. Try again.'],
                ]);
            }
            // The policy matches no row for somebody else's item and does not throw.
            if ($changed !== []) {
                try {
                    $this->settlePoints($supabase, $id, $withdrawn);
                } catch (SupabaseException $e) {
                    report($e);
                }
            }
        }

        HubCache::invalidate([HubCache::item($id), HubCache::ITEMS]);

        // The public page says nothing found for a withdrawn item, to its author too.
        return redirect($withdrawn ? '/item/'.$id.'/withdrawn' : '/item/'.$id);
    }

    /** The item's points follow whether it is live. The author is read back because a restore is the author's, not a moderator's. */
    private function settlePoints(Client $supabase, string $id, bool $withdrawn): void
    {
        if ($withdrawn) {
            CommunityPoints::revoke(CommunityPoints::ITEM, $id);

            return;
        }
        $item = $supabase->from('item')->select('author_id')->eq('id', $id)->maybeSingle();
        CommunityPoints::award($item['author_id'] ?? null, CommunityPoints::ITEM, $id);
    }

    /** @return list<string> Lower case, trimmed, no blanks, at most eight. */
    public static function tags(string $typed): array
    {
        $tags = array_values(array_filter(array_map(fn ($tag) => mb_strtolower(trim($tag)), explode(',', $typed)), fn ($tag) => $tag !== ''));

        return array_slice($tags, 0, 8);
    }
}
