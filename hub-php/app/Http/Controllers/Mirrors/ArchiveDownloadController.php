<?php

namespace App\Http\Controllers\Mirrors;

use App\Domain\Downloads\Downloads;
use App\Domain\Mirrors\Sources;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * `GET /api/v1/archives/{sha256}/download/{mirrorId}`, the mirror URL the
 * archive search hands pr-downloader. Counts the download like the site's
 * download buttons do, then sends the client to that mirror's copy.
 */
class ArchiveDownloadController extends Controller
{
    public function download(Request $request, string $sha256, string $mirrorId): RedirectResponse|JsonResponse
    {
        $copy = DB::table('archive as a')
            ->join('archive_mirror as am', 'am.archive_id', '=', 'a.id')
            ->join('mirror as m', 'm.id', '=', 'am.mirror_id')
            ->where('a.sha256', $sha256)->where('a.state', 'listed')->whereIn('a.kind', ['map', 'game'])
            ->where('m.id', $mirrorId)->where('m.enabled', true)->where('m.healthy', true)
            ->first(['a.kind', 'a.internal_name', 'a.shortname', 'a.filename', 'm.base_url']);
        if ($copy === null) {
            return Api::error('No such copy.', 404);
        }

        $isGame = $copy->kind === 'game';
        // A file with no map or game row to count against still downloads.
        Downloads::record((string) $copy->kind, (string) ($isGame ? $copy->shortname : $copy->internal_name), $request);

        return redirect()->away($copy->base_url.'/'.($isGame ? 'games' : 'maps').'/'.Sources::segment((string) $copy->filename));
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }
}
