<?php

namespace App\Http\Controllers\Mirrors;

use App\Domain\Mirrors\ArchiveSearch;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /api/v1/archives/search?springname=&category=`, the springfiles-shaped
 * lookup pr-downloader asks for maps and games springfiles lacks.
 */
class ArchiveSearchController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $name = $request->query('springname');
        if (! is_string($name) || $name === '' || mb_strlen($name) > 256) {
            return Api::error('"springname" must be a non-empty string of at most 256 characters.', 400);
        }
        $category = $request->query('category');

        return Api::json(ArchiveSearch::find($name, is_string($category) ? $category : null), 200, 'no-store');
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }
}
