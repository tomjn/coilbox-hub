<?php

namespace App\Http\Controllers\Gallery;

use App\Domain\Container\Json;
use App\Domain\Downloads\Downloads;
use App\Domain\Gallery\ApiItems;
use App\Domain\Gallery\ApiPublish;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\Items;
use App\Domain\Gallery\Listings;
use App\Domain\Gallery\Publisher;
use App\Domain\Gallery\SearchParams;
use App\Domain\Points\CommunityPoints;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\Widgets;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use App\Support\HubCache;
use App\Support\Site;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `/api/v1/items`, the desktop app's gallery: list and search, one item,
 * publish, and the import ping.
 */
class ItemsApiController extends Controller
{
    /**
     * The same filters, order and page size `/gallery` uses. An unknown
     * parameter or kind is a 400, never a filter quietly not applying.
     */
    public function index(Request $request): JsonResponse
    {
        $parsed = ApiItems::parseFilters(SearchParams::fromRequest($request));
        if (! $parsed['ok']) {
            return Api::error($parsed['error'], 400);
        }
        $filters = $parsed['filters'];

        $rows = fn (int $start, int $size) => Listings::readPage($filters, $start, $size);

        if (! $parsed['widgets'] && ! $parsed['skins']) {
            $page = $rows(($filters->page - 1) * GalleryQuery::PAGE_SIZE, GalleryQuery::PAGE_SIZE);
            if ($page['error'] !== null) {
                return Api::error('The gallery could not be read just now.', 503);
            }

            return Api::json(ApiItems::listBody($page['items'], $filters->page, $page['count']));
        }

        $page = Listings::mixed($filters, $rows, $parsed['skins']);
        if ($page['error'] !== null) {
            return Api::error('The gallery could not be read just now.', 503);
        }
        $site = Site::url();
        $items = array_map(fn (array $card) => match (true) {
            isset($card['widget']) => ApiItems::listingRow($card['widget'], Widgets::KIND, $site),
            isset($card['skin']) => ApiItems::listingRow($card['skin'], Skins::KIND, $site),
            default => $card['item'],
        }, $page['cards']);

        return Api::json(ApiItems::listBody($items, $filters->page, $page['count']));
    }

    /**
     * One item, with `container_url` pointing at `/i/<id>`. A withdrawn item
     * is not live, so it is "not found" here too.
     */
    public function show(string $id): JsonResponse
    {
        try {
            $item = Items::summaries(Items::live()->where('item.id', $id))[0] ?? null;
        } catch (QueryException) {
            $item = null;
        }
        if ($item === null) {
            return Api::error('No such item.', 404);
        }

        return Api::json(ApiItems::itemBody($item, Site::url().'/i/'.$item['id']));
    }

    /**
     * Publish with a bearer token, through the same {@see Publisher} the form
     * uses. Nothing in the body about who is publishing is trusted.
     */
    public function store(Request $request): JsonResponse
    {
        $auth = Bearer::authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $body = Json::decode($request->getContent());
        if ($body === null && trim($request->getContent()) !== 'null') {
            return Api::error('The request body must be JSON.', 400);
        }

        $parsed = ApiPublish::parseBody($body);
        if (! $parsed['ok']) {
            return Api::error($parsed['error'], 400);
        }

        $outcome = Publisher::publish($auth->userId, $parsed['fields']);
        if (! $outcome['ok']) {
            return Api::error($outcome['reason'], ApiPublish::statusForFailure($outcome['status']));
        }

        CommunityPoints::award($auth->userId, CommunityPoints::ITEM, (string) $outcome['item']['id']);

        // The same listings the publish form marks stale.
        HubCache::invalidate([HubCache::ITEMS]);

        return Api::json(ApiItems::itemBody($outcome['item'], Site::url().'/i/'.$outcome['item']['id']), 201);
    }

    /**
     * Coilbox pings this once an import from a hub link has been applied
     * (coilbox#1361). Fire and forget, so success is a bare 204. No sign in,
     * the same as `/i/<id>`.
     */
    public function imported(Request $request, string $id): JsonResponse|Response
    {
        // Nothing is counted for an id that never existed or a withdrawn one.
        if (! Downloads::record('item', $id, $request)) {
            return Api::error('No such item.', 404);
        }

        return new Response('', 204, Api::CORS_HEADERS);
    }
}
