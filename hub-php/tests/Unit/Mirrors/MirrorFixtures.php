<?php

namespace Tests\Unit\Mirrors;

use Illuminate\Support\Facades\DB;

/** Reads the copies of the mirror repository's protocol fixtures. */
trait MirrorFixtures
{
    private static function fixture(string $name): string
    {
        return file_get_contents(__DIR__.'/../../Fixtures/mirror/'.$name);
    }

    /** @return array<string, string> */
    private static function fixtureKeys(): array
    {
        return json_decode(self::fixture('keys.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Configures the hub with its fixture key and adds the mirror
     * `jj-darkstars`. `$columns` adds or replaces columns of the mirror.
     *
     * @param  array<string, mixed>  $columns
     */
    private function seedHubMirror(array $columns = []): void
    {
        config([
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
            'hub.mirrors.reservation' => 86400, 'app.url' => 'https://hub.test',
        ]);
        DB::table('mirror')->insert($columns + [
            'id' => 'jj-darkstars', 'name' => 'jj.darkstars.co.uk', 'base_url' => 'https://mirror.test',
            'public_key' => self::fixtureKeys()['mirror_public_key'], 'enabled' => true, 'healthy' => true,
            'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }
}
