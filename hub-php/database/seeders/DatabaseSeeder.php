<?php

namespace Database\Seeders;

use App\Supabase\Local\StagedObjects;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * A few games for a hub on a developer's machine (#723), so the catalogue is
 * not empty. Made up here, never copied from production. `php artisan
 * db:seed` refuses outside `APP_ENV=local` and the tests.
 */
class DatabaseSeeder extends Seeder
{
    private const GAMES = [
        ['shortname' => 'sample-skirmish', 'display_name' => 'Sample Skirmish', 'description' => 'A made up game for working on the hub locally. It has a logo.', 'logo' => true],
        ['shortname' => 'sample-conquest', 'display_name' => 'Sample Conquest', 'description' => 'A second made up game, with no logo.', 'logo' => false],
        ['shortname' => 'sample-mod', 'display_name' => 'Sample Mod', 'description' => 'A made up game built on Sample Skirmish.', 'logo' => false, 'base_game' => 'sample-skirmish'],
    ];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \RuntimeException('The seeder only runs with APP_ENV=local.');
        }
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        foreach (self::GAMES as $i => $game) {
            if (DB::table('game')->where('shortname', $game['shortname'])->exists()) {
                continue;
            }
            $id = sprintf('00000000-0000-4000-8000-%012d', $i + 1);
            $logo = $game['logo'] ? self::logo($game['shortname']) : null;
            DB::table('game')->insert([
                'id' => $id,
                'shortname' => $game['shortname'],
                'display_name' => $game['display_name'],
                'description' => $game['description'],
                'links' => '[]',
                'conquest_factions' => '[]',
                'base_game' => $game['base_game'] ?? null,
                'logo_path' => $logo['path'] ?? null,
                'logo_hash' => $logo['hash'] ?? null,
                'logo_staged_tier' => $logo === null ? null : 'bucket',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('game_version')->insert([
                'game_id' => $id,
                'version' => '1.0',
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ]);
        }
    }

    /**
     * Draws a plain logo and keeps it in the staged bucket, as an upload is
     * kept before promotion, so the page serves it from the hub.
     *
     * @return array{path: string, hash: string}
     */
    private static function logo(string $shortname): array
    {
        $image = imagecreatetruecolor(128, 128);
        imagefill($image, 0, 0, imagecolorallocate($image, 37, 99, 235));
        imagefilledrectangle($image, 32, 32, 95, 95, imagecolorallocate($image, 250, 204, 21));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        $hash = hash('sha256', $bytes);
        $path = 'games/'.$shortname.'/logo-'.substr($hash, 0, 16).'.png';
        StagedObjects::upload($path, $bytes, 'image/png', true);

        return ['path' => $path, 'hash' => $hash];
    }
}
