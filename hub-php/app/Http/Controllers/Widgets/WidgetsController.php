<?php

namespace App\Http\Controllers\Widgets;

use App\Domain\Gallery\GalleryQuery;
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

        return view('widgets.show', [
            'title' => $widget['title'],
            'description' => $widget['description'] ?: 'A widget by '.$widget['author'].'.',
            'widget' => $widget,
            // Coilbox reads the listing from the API, then installs from its source address.
            'shareUrl' => Site::importOrigin().'/api/v1/widgets/'.rawurlencode($widget['id']),
            'filters' => GalleryQuery::parseFilters([]),
        ]);
    }
}
