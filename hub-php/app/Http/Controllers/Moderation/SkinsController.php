<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Data\DataException;
use App\Domain\Moderation\Access;
use App\Domain\Skins\SkinModeration;
use App\Domain\Skins\Skins;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Removing and restoring a skin listing (#978). The forms are on the skin's
 * page for a moderator, and removing is also on each skin report in the queue.
 * `from=queue` comes back to the queue rather than the page.
 */
class SkinsController extends ModerationController
{
    private const NOT_SAVED = 'The hub could not save that. Try again in a few minutes.';

    public function remove(Request $request): RedirectResponse
    {
        $client = Access::moderatorClient();
        $userId = HubSession::userId();
        if ($client === null || $userId === null) {
            return $this->back('/moderation');
        }
        $skinId = (string) $request->input('skin_id', '');
        try {
            $closed = SkinModeration::remove($client, $userId, $skinId);
        } catch (DataException|QueryException $e) {
            report($e);

            return self::landing($request, $skinId, false, self::NOT_SAVED);
        }
        if ($closed === null) {
            return self::landing($request, $skinId, false, 'Nothing changed. That skin is not listed, or another moderator got there first.');
        }
        $reports = $closed === 0 ? '' : ($closed === 1 ? ' 1 report on it is upheld.' : " {$closed} reports on it are upheld.");

        return self::landing($request, $skinId, true, 'Removed the listing.'.$reports, ['restoreSkin' => $skinId]);
    }

    public function restore(Request $request): RedirectResponse
    {
        $userId = HubSession::userId();
        if (Access::moderatorClient() === null || $userId === null) {
            return $this->back('/moderation');
        }
        $skinId = (string) $request->input('skin_id', '');
        try {
            $restored = SkinModeration::restore($userId, $skinId);
        } catch (QueryException $e) {
            report($e);

            return self::landing($request, $skinId, false, self::NOT_SAVED);
        }

        return $restored
            ? self::landing($request, $skinId, true, 'Restored the listing. It is in the gallery again. Its reports are open again.')
            : self::landing($request, $skinId, false, 'Nothing changed. That skin is not removed, or another moderator got there first.');
    }

    /** @param array<string, string> $extra */
    private static function landing(Request $request, string $skinId, bool $ok, string $message, array $extra = []): RedirectResponse
    {
        // A skin that is not there has no page to say so on.
        $queue = $request->input('from') === 'queue' || SkinModeration::reported([$skinId]) === [];
        $state = ['ok' => $ok, 'message' => $message] + ($queue ? $extra : []);

        return $queue
            ? redirect('/moderation')->with('reportsState', $state)
            : redirect(Skins::pagePath($skinId))->with('skinModeration', $state);
    }
}
