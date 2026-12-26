<?php

namespace App\Http\Controllers\Moderation;

use App\Domain\Mirrors\ArchivePages;
use App\Domain\Mirrors\Removal;
use App\Domain\Moderation\Access;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * `/moderation/archives`, maps and games uploaded to hub mirrors: the ones
 * players reported as not matching their facts, then the newest uploads and
 * the newest removals.
 */
class ArchivesController extends ModerationController
{
    public function index(Request $request): View|RedirectResponse
    {
        $client = Access::moderatorCaller();
        if ($client === null) {
            return Access::refuse('/moderation/archives');
        }
        $q = $request->query('q');
        $term = is_string($q) ? trim($q) : '';

        try {
            $data = ArchivePages::moderation($client, $term);
        } catch (QueryException) {
            $data = null;
        }

        return view('moderation.archives', [
            'term' => $term,
            'error' => ! is_array($data),
            'reported' => is_array($data['reported'] ?? null) ? $data['reported'] : [],
            'recent' => is_array($data['recent'] ?? null) ? $data['recent'] : [],
            'removed' => is_array($data['removed'] ?? null) ? $data['removed'] : [],
        ]);
    }

    public function remove(Request $request): RedirectResponse
    {
        $client = Access::moderatorCaller();
        if ($client === null) {
            return $this->back('/moderation/archives');
        }
        $note = trim((string) $request->input('note', ''));
        $state = Removal::remove(
            $client,
            (string) $request->input('archive_id', ''),
            (string) $request->input('reason', ''),
            $note === '' ? null : $note,
        );

        $return = (string) $request->input('return', '');
        $redirect = $this->isLocalPath($return) ? redirect($return) : redirect()->back(fallback: '/moderation/archives');

        return $redirect->with('archivesState', $state);
    }

    /** A path on this site: one leading slash, no second slash, backslash or scheme. */
    private function isLocalPath(string $path): bool
    {
        return preg_match('#^/(?![/\\\\])[^\\\\:\r\n]*\z#', $path) === 1;
    }

    public function dismiss(Request $request): RedirectResponse
    {
        $client = Access::moderatorCaller();
        if ($client === null) {
            return $this->back('/moderation/archives');
        }
        $state = Removal::dismiss($client, (string) $request->input('archive_id', ''));

        return redirect()->back(fallback: '/moderation/archives')->with('archivesState', $state);
    }
}
