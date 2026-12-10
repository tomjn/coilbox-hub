<?php

namespace App\Http\Controllers\Widgets;

use App\Auth\HubSession;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Moderation\Access;
use App\Domain\Widgets\WidgetEdit;
use App\Domain\Widgets\WidgetOwnership;
use App\Domain\Widgets\Widgets;
use App\Http\Controllers\Controller;
use App\Support\Site;
use Illuminate\View\View;

/** A widget listing's page (#710). */
class WidgetsController extends Controller
{
    public function show(string $id): View
    {
        $widget = Widgets::find($id) ?? abort(404);
        $userId = HubSession::userId();
        $owner = $userId !== null && $widget['owner_user_id'] === $userId;

        return view('widgets.show', [
            'title' => $widget['title'],
            'description' => $widget['description'] ?: 'A widget by '.$widget['author'].'.',
            'widget' => $widget,
            'widgetPath' => Widgets::pagePath($widget['id']),
            // Coilbox reads the listing from the API, then installs from its source address.
            'shareUrl' => Site::importOrigin().'/api/v1/widgets/'.rawurlencode($widget['id']),
            'filters' => GalleryQuery::parseFilters([]),
            'canEdit' => WidgetEdit::mayEdit($widget, $userId, fn () => Access::isModerator(HubSession::caller())),
            // Signed in and not the owner. Signed out visitors see nothing to ask.
            'canAsk' => $userId !== null && ! $owner,
            'asked' => $userId !== null && ! $owner && WidgetOwnership::asked($userId, $widget['id']),
        ]);
    }
}
