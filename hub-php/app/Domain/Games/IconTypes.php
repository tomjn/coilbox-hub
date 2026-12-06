<?php

namespace App\Domain\Games;

use App\Data\Client;
use App\Data\DataException;
use App\Domain\Assets\Asset;
use App\Domain\Assets\AssetResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * A game's map icons (#896): the icon types its facts listed in
 * `game_icon_type`, each unit's `game_unit.icon_type`, and the approved
 * picture of each icon type. `docs/unit-icons.md` is the contract.
 */
final class IconTypes
{
    public const FORMAT = 'coilbox-hub-game-icons';

    public const VERSION = 1;

    /**
     * Whether the game's facts listed this icon type, or null when the read
     * failed. Upload asks this before it takes an icon's picture.
     */
    public static function isListed(string $shortname, string $name): ?bool
    {
        try {
            return DB::table('game_icon_type')
                ->join('game', 'game.id', '=', 'game_icon_type.game_id')
                ->where('game.shortname', $shortname)
                ->where('game_icon_type.name', $name)
                ->exists();
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * One game's icons in the shape `GET /api/v1/games/{shortname}/icons`
     * answers, or null for a game nobody holds or one hidden from `$client`.
     * The game is found through `$client`, so the row rules decide what is
     * hidden. The rest is read once the game is known to be visible.
     *
     * @return array<string, mixed>|null
     *
     * @throws DataException when a read fails
     */
    public static function load(Client $client, string $shortname): ?array
    {
        $game = $client->from('game')->select('id,shortname')->eq('shortname', $shortname)->maybeSingle();
        if ($game === null) {
            return null;
        }

        try {
            $types = DB::table('game_icon_type')->where('game_id', $game['id'])->orderBy('name')->get(['name', 'size']);
            $units = DB::table('game_unit')->where('game_id', $game['id'])->whereNull('removed_at')->whereNotNull('icon_type')
                ->orderBy('unit_name')->pluck('icon_type', 'unit_name')->all();
        } catch (QueryException $e) {
            throw new DataException($e->getMessage());
        }

        $pictures = self::pictures($client, (string) $game['shortname']);

        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'shortname' => $game['shortname'],
            'icon_types' => $types->map(fn ($type) => [
                'name' => (string) $type->name,
                'size' => (float) $type->size,
                'picture' => $pictures[(string) $type->name] ?? null,
            ])->all(),
            // An object even when empty, so a reader can always look a unit up.
            'units' => (object) array_map('strval', $units),
        ];
    }

    /**
     * The approved picture of each of the game's icon types, by name. A row
     * whose bytes the store lost is left out, as the resolver leaves it out.
     *
     * @return array<string, array{url: string, width: int, height: int}>
     *
     * @throws DataException when the read fails
     */
    private static function pictures(Client $client, string $shortname): array
    {
        $rows = $client->from('asset')
            ->select('icon_type,tier,path,width,height')
            ->eq('game', $shortname)
            ->not('icon_type', 'is', null)
            ->eq('variant', Asset::ICON_VARIANT)
            ->eq('moderation', 'approved')
            ->is('bytes_missing_at', null)
            ->get();

        $pictures = [];
        foreach ($rows as $row) {
            $pictures[(string) $row['icon_type']] = [
                'url' => AssetResolver::assetTierUrl((string) $row['tier'], (string) $row['path']),
                'width' => (int) $row['width'],
                'height' => (int) $row['height'],
            ];
        }

        return $pictures;
    }
}
