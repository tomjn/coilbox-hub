<?php

namespace App\Domain\Replays;

use App\Support\Site;
use Illuminate\Support\Facades\DB;

/**
 * The wire shape of `GET /api/v1/lobby-servers` (#810): the servers `/servers`
 * lists, by name, with what Coilbox needs to show one and connect to it.
 * `docs/lobby-servers.md` is the contract.
 */
final class LobbyServerList
{
    public const FORMAT = 'coilbox-hub-lobby-servers';

    public const VERSION = 1;

    /** @return array<string, mixed> */
    public static function body(): array
    {
        $servers = DB::table('lobby_server')->where('listed', true)->whereNotNull('slug')->orderBy('label')->orderBy('id')->get();
        $ids = $servers->pluck('id')->all();
        $addresses = DB::table('lobby_server_address')->whereIn('lobby_server_id', $ids)->orderBy('host')->orderBy('port')->get()->groupBy('lobby_server_id');
        $held = LobbyServerPages::held($ids);
        $picture = fn (object $s, string $kind) => ($path = LobbyServerPages::pictureUrl($s, $kind)) === null ? null : Site::absolute($path);

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'servers' => $servers->map(fn (object $s) => [
                'slug' => (string) $s->slug,
                'name' => (string) $s->label,
                'description' => $s->description,
                'website' => $s->website,
                'discord' => $s->discord,
                'map_service_url' => $s->map_service_url,
                'page' => Site::absolute('/servers/'.$s->slug),
                'icon' => $picture($s, 'icon'),
                'banner' => $picture($s, 'banner'),
                // Each address has its own protocol and TLS (#835), so Beyond All Reason's plain and TLS addresses can differ.
                'addresses' => ($addresses[$s->id] ?? collect())->map(fn (object $a) => [
                    'host' => (string) $a->host,
                    'port' => (int) $a->port,
                    'protocol' => $a->protocol,
                    'tls' => $a->tls,
                    'self_signed' => (bool) $a->self_signed,
                ])->values()->all(),
                'games' => array_map(fn (array $g) => ['name' => $g['name'], 'shortname' => $g['shortname']], $held[$s->id]['games'] ?? []),
            ])->all(),
        ];
    }
}
