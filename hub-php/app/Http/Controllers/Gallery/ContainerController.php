<?php

namespace App\Http\Controllers\Gallery;

use App\Domain\Container\Json;
use App\Domain\Gallery\Items;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The raw container at `/i/<id>` and the whole public gallery at `/export`,
 * ported from `app/i/[id]/route.ts` and `app/export/route.ts`.
 *
 * Containers are read as jsonb text and decoded here into objects, so a `{}`
 * inside one is served as `{}` and not turned into `[]` on the way through.
 */
class ContainerController extends Controller
{
    private const EXPORT_COLUMNS = ['id', 'kind', 'mode', 'title', 'description', 'game_name', 'game_key', 'map_name', 'tags', 'container', 'author_name', 'created_at', 'updated_at'];

    /**
     * What an Import button points Coilbox at. These URLs get pasted into
     * Discord and outlive the site's look, so this stays apart from the item
     * page. Only a live item is read, so a withdrawn one is "not found".
     */
    public function show(string $id): Response|JsonResponse
    {
        try {
            $row = Items::first(Items::live()->where('item.id', $id)->select('item.container'));
        } catch (QueryException) {
            $row = null;
        }
        if ($row === null) {
            return new JsonResponse(['error' => 'No such item.'], 404, Api::CORS_HEADERS);
        }

        // Short, because withdrawing something has to take it away. Long
        // enough to absorb a link shared into a busy channel.
        return new Response(Json::encode(Json::decode((string) $row['container'])), 200, Api::CORS_HEADERS + [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'public, max-age=60, s-maxage=60',
        ]);
    }

    /**
     * The exit: the backup, and what lets the community rehost everything if
     * the hub is ever abandoned. Live items only.
     */
    public function export(): Response|JsonResponse
    {
        try {
            $rows = Items::rows(Items::live()->select(array_map(fn (string $column) => 'item.'.$column, self::EXPORT_COLUMNS))
                ->orderByDesc('item.created_at')->orderBy('item.id'));
        } catch (QueryException $e) {
            report($e);

            return new JsonResponse(['error' => 'The gallery could not be read just now.'], 503, Api::CORS_HEADERS);
        }

        $items = array_map(function (array $row) {
            $row['container'] = Json::decode((string) $row['container']);

            return (object) $row;
        }, $rows);

        $body = Json::encode((object) [
            'format' => 'coilbox-hub-export',
            'version' => 1,
            'count' => count($items),
            'items' => $items,
        ]);

        return new Response($body, 200, Api::CORS_HEADERS + [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'public, max-age=300, s-maxage=300',
            'Content-Disposition' => 'inline; filename="coilbox-hub.json"',
        ]);
    }
}
