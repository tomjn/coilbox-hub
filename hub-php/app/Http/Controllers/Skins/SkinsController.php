<?php

namespace App\Http\Controllers\Skins;

use App\Domain\Gallery\GalleryQuery;
use App\Domain\Skins\Skins;
use App\Http\Controllers\Controller;
use App\Support\Site;
use Illuminate\View\View;

/** A skin listing's page (#975). */
class SkinsController extends Controller
{
    public function show(string $id): View
    {
        $skin = Skins::find($id) ?? abort(404);

        return view('skins.show', [
            'title' => $skin['title'],
            'description' => $skin['description'] ?? ($skin['author'] !== null ? 'A skin by '.$skin['author'].'.' : 'A Coilbox skin.'),
            'skin' => $skin,
            // Coilbox reads the listing from the API, then installs from its repo (coilbox#5805).
            'shareUrl' => Site::importOrigin().'/api/v1/skins/'.rawurlencode($skin['id']),
            'filters' => GalleryQuery::parseFilters([]),
        ]);
    }
}
