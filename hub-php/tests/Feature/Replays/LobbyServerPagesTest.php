<?php

namespace Tests\Feature\Replays;

use App\Domain\Assets\StagedObjects;
use App\Domain\Assets\StagedStorage;
use App\Domain\Games\ImageUpload;
use App\Domain\Replays\LobbyServers;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Moderation\ModerationTestCase;

/** The public `/servers` pages, the moderators' form for them (#808) and `GET /api/v1/lobby-servers` (#810). */
class LobbyServerPagesTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const BAR = 'server4.beyondallreason.info';

    private const SPRING = 'lobby.springrts.com';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        Storage::fake('staged');
        $this->grantCapability();
    }

    private function server(string $label, string $host, ?string $slug): int
    {
        $this->assertSame([], LobbyServers::add(['label' => $label, 'host' => $host, 'port' => 8200], self::MODERATOR)['errors']);
        $id = (int) DB::table('lobby_server')->where('label', $label)->value('id');
        if ($slug !== null) {
            $this->assertNull(LobbyServers::setSlug($id, $slug));
        }

        return $id;
    }

    private function replay(int $n, string $host, string $game, ?string $map, string $state = 'listed'): string
    {
        $gameId = str_pad((string) $n, 32, '0', STR_PAD_LEFT);
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => $state, 'sha256' => str_pad((string) $n, 64, '0', STR_PAD_LEFT), 'size' => 100,
            'uploader' => self::MODERATOR, 'upload_id' => '00000000-0000-0000-0000-000000000000', 'summary' => '{}', 'duration' => 60,
            'game' => $game, 'map' => $map, 'lobby_host' => $host, 'lobby_port' => 8200,
            'created_at' => '2026-11-30 12:00:00.000000', 'updated_at' => '2026-11-30 12:00:00.000000',
        ]);

        return $gameId;
    }

    private function player(int $serverId, int $account, string ...$gameIds): void
    {
        $id = DB::table('player')->insertGetId([
            'lobby_server_id' => $serverId, 'account_id' => $account, 'name' => 'P'.$account,
            'first_seen' => '2026-11-30 12:00:00', 'last_seen' => '2026-11-30 12:00:00', 'replays' => count($gameIds),
        ]);
        foreach ($gameIds as $gameId) {
            DB::table('player_replay')->insert([
                'game_id' => $gameId, 'number' => $account, 'player_id' => $id, 'name' => 'P'.$account, 'played_at' => '2026-11-30 12:00:00',
            ]);
        }
    }

    /** @param array<string, mixed> $over */
    private function save(int $id, array $over = []): TestResponse
    {
        return $this->signedIn()->post('/moderation/lobby-servers/'.$id, $over + [
            'label' => 'Beyond All Reason', 'description' => '', 'website' => '', 'discord' => '', 'listed' => '1',
        ]);
    }

    /** @param array<string, mixed> $settings */
    private function connection(int $serverId, string $host, int $port, array $settings): TestResponse
    {
        $id = DB::table('lobby_server_address')->where('lobby_server_id', $serverId)->where('host', $host)->where('port', $port)->value('id');

        return $this->signedIn()->post('/moderation/lobby-servers/addresses/connection', ['id' => (string) $id] + $settings);
    }

    private static function png(int $width = 4, int $height = 4): UploadedFile
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bytes = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\x40", $width * 4), $height))).$chunk('IEND', '');

        return UploadedFile::fake()->createWithContent('icon.png', $bytes);
    }

    public function test_a_server_with_replays_shows_its_games_and_counts(): void
    {
        $bar = $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->server('Spring', self::SPRING, 'spring');
        $one = $this->replay(1, self::BAR, 'Beyond All Reason', 'Supreme Isthmus');
        $two = $this->replay(2, self::BAR, 'Beyond All Reason', 'Supreme Isthmus');
        $this->replay(3, self::BAR, 'Zero-K', 'Comet Catcher');
        $this->replay(4, self::BAR, 'Hidden Game', 'Secret Map', 'removed');
        $this->player($bar, 10, $one, $two);
        $this->player($bar, 11, $one);

        $this->get('/servers')->assertOk()
            ->assertSee('href="/servers/bar"', false)
            ->assertSeeTextInOrder(['Beyond All Reason', '3 replays', '2 players from 2 replays', 'Beyond All Reason', '2 replays', 'Zero-K', '1 replay'])
            ->assertSeeTextInOrder(['Spring', 'No data'])
            ->assertSeeText('Figures last worked out')
            ->assertDontSeeText('Hidden Game');

        $this->get('/servers/bar')->assertOk()
            ->assertSeeText('3 replays')->assertSeeText('From 3 replays.')
            ->assertSeeText('2 players')->assertSeeText('From 2 replays.')
            ->assertSeeTextInOrder(['Games', 'Zero-K', 'Most played maps', 'Supreme Isthmus', '2 replays', 'Comet Catcher', '1 replay'])
            ->assertSee('href="/replays?server=bar"', false)
            ->assertSeeText(self::BAR)->assertSeeText('8200')
            ->assertSeeText('Figures last worked out')
            ->assertDontSeeText('Secret Map')->assertDontSee('noindex');

        $this->get('/servers/spring')->assertOk()->assertSeeText('No data')->assertDontSee('/replays?server=', false);
    }

    public function test_an_unlisted_server_leaves_the_list_and_the_sitemap_but_its_page_still_opens(): void
    {
        $bar = $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->server('Spring', self::SPRING, 'spring');

        $this->save($bar, ['listed' => null])->assertSessionHas('lobbyServersState.ok', true);

        $this->get('/servers')->assertOk()->assertDontSee('href="/servers/bar"', false)->assertSee('href="/servers/spring"', false);
        $this->get('/servers/bar')->assertOk()->assertSeeText('Beyond All Reason')->assertSee('noindex');
        $this->get('/sitemap.xml')->assertOk()->assertSee('/servers/spring</loc>', false)->assertDontSee('/servers/bar</loc>', false);

        $this->save($bar)->assertSessionHas('lobbyServersState.ok', true);
        $this->get('/servers')->assertSee('href="/servers/bar"', false);
    }

    public function test_the_maps_figure_counts_only_the_replays_that_name_a_map(): void
    {
        $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->replay(1, self::BAR, 'Zero-K', 'Comet Catcher');
        $this->replay(2, self::BAR, 'Zero-K', null);

        $this->get('/servers/bar')->assertOk()->assertSeeTextInOrder(['Most played maps', 'Comet Catcher', 'From 1 replay.']);
    }

    public function test_the_moderators_pages_say_unlisting_takes_a_server_off_coilbox_too(): void
    {
        $id = $this->server('Beyond All Reason', self::BAR, 'bar');

        $this->signedIn()->get('/moderation/lobby-servers/'.$id)->assertOk()
            ->assertSeeText('Shown on the servers list and to Coilbox.');

        DB::table('lobby_server')->where('id', $id)->update(['listed' => false]);
        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSeeText('It is left off the servers list and Coilbox');
    }

    public function test_removing_an_address_reads_correctly_for_one_replay_and_for_several(): void
    {
        $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->replay(1, self::BAR, 'Zero-K', null);

        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSeeText('The 1 replay sent with it keeps the address, but belongs to no server');

        $this->replay(2, self::BAR, 'Zero-K', null);
        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSeeText('The 2 replays sent with it keep the address, but belong to no server');
    }

    public function test_the_moderators_list_only_promises_an_unlisted_page_that_exists(): void
    {
        $id = $this->server('Nameless', self::BAR, null);
        DB::table('lobby_server')->where('id', $id)->update(['listed' => false]);

        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSeeText('Unlisted.')->assertDontSeeText('its page still opens');

        $this->assertNull(LobbyServers::setSlug($id, 'nameless'));
        $this->signedIn()->get('/moderation/lobby-servers')->assertSeeText('its page still opens');
    }

    public function test_a_server_with_no_address_name_has_no_page_and_is_not_listed(): void
    {
        $this->server('Nameless', self::BAR, null);

        $this->get('/servers')->assertOk()->assertDontSeeText('Nameless')->assertSeeText('No lobby server is listed yet.');
        $this->get('/servers/nameless')->assertNotFound();
    }

    public function test_a_moderator_sets_every_field_and_the_page_shows_them(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');

        $this->signedIn()->get('/moderation/lobby-servers/'.$id)->assertOk()->assertSee('name="description"', false);
        $this->save($id, [
            'description' => 'The main server.', 'website' => 'https://www.beyondallreason.info/', 'discord' => 'https://discord.gg/beyond-all-reason',
        ])->assertSessionHas('lobbyServersState.ok', true);
        $this->connection($id, self::BAR, 8200, ['protocol' => 'tasserver', 'tls' => 'stls'])->assertSessionHas('lobbyServersState.ok', true);

        $this->get('/servers/bar')->assertOk()
            ->assertSeeText('Beyond All Reason')->assertSeeText('The main server.')
            ->assertSee('href="https://www.beyondallreason.info/"', false)->assertSee('href="https://discord.gg/beyond-all-reason"', false)
            ->assertSeeText('Uberserver')->assertDontSeeText('TASServer')->assertSeeText('STLS');
    }

    public function test_one_server_can_have_a_plain_uberserver_address_and_a_tachyon_address_with_tls(): void
    {
        $bar = $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->signedIn()->post('/moderation/lobby-servers/addresses', [
            'id' => (string) $bar, 'host' => self::BAR, 'port' => '443', 'protocol' => 'tachyon', 'tls' => 'direct',
        ])->assertSessionHas('lobbyServersState.ok', true);
        $this->connection($bar, self::BAR, 8200, ['protocol' => 'tasserver', 'tls' => 'none'])->assertSessionHas('lobbyServersState.ok', true);

        $this->get('/servers/bar')->assertOk()
            ->assertSeeTextInOrder([self::BAR.':443', 'Protocol', 'Tachyon', 'TLS', 'TLS from the start of the connection', self::BAR.':8200', 'Protocol', 'Uberserver', 'TLS', 'No TLS']);

        $this->assertSame([
            ['host' => self::BAR, 'port' => 443, 'protocol' => 'tachyon', 'tls' => 'direct', 'self_signed' => false],
            ['host' => self::BAR, 'port' => 8200, 'protocol' => 'tasserver', 'tls' => 'none', 'self_signed' => false],
        ], $this->getJson('/api/v1/lobby-servers')->assertOk()->json('servers.0.addresses'));
        $this->assertSame(1, DB::table('lobby_server')->count());
    }

    public function test_the_server_form_no_longer_has_protocol_tls_or_the_self_signed_tick(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');

        $this->signedIn()->get('/moderation/lobby-servers/'.$id)->assertOk()
            ->assertSee('name="description"', false)
            ->assertDontSee('name="protocol"', false)->assertDontSee('name="tls"', false)->assertDontSee('name="self_signed"', false);
        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSee('action="/moderation/lobby-servers/addresses/connection"', false)->assertSee('name="protocol"', false)->assertSeeText('Uberserver');
    }

    public function test_saving_the_server_form_does_not_touch_an_addresss_connection_settings(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');
        $this->connection($id, self::BAR, 8200, ['protocol' => 'tachyon', 'tls' => 'direct', 'self_signed' => '1']);

        $this->save($id, ['protocol' => 'tasserver', 'tls' => 'none', 'self_signed' => '']);

        $address = DB::table('lobby_server_address')->first();
        $this->assertSame(['tachyon', 'direct', true], [$address->protocol, $address->tls, (bool) $address->self_signed]);
    }

    public function test_a_connection_setting_the_hub_cannot_use_is_refused_and_changes_nothing(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');
        $this->connection($id, self::BAR, 8200, ['protocol' => 'tasserver', 'tls' => 'none'])->assertSessionHas('lobbyServersState.ok', true);

        foreach ([['protocol' => 'telnet'], ['tls' => 'yes'], ['protocol' => ['tasserver']]] as $bad) {
            $this->connection($id, self::BAR, 8200, $bad + ['protocol' => 'tasserver', 'tls' => 'none'])->assertSessionHas('lobbyServersState.ok', false);
        }
        $this->signedIn()->post('/moderation/lobby-servers/addresses/connection', ['id' => '9999', 'protocol' => 'tachyon'])
            ->assertSessionHas('lobbyServersState.ok', false);
        $this->signedIn()->post('/moderation/lobby-servers/addresses', ['id' => (string) $id, 'host' => 'x.example', 'port' => '1', 'tls' => 'yes'])
            ->assertSessionHas('lobbyServersState.ok', false);
        $this->signedIn()->post('/moderation/lobby-servers', ['label' => 'New', 'host' => 'y.example', 'port' => '1', 'protocol' => 'telnet'])
            ->assertSessionHas('lobbyServersState.ok', false)->assertSessionHas('lobbyServersProblems.protocol');

        $address = DB::table('lobby_server_address')->where('host', self::BAR)->first();
        $this->assertSame(['tasserver', 'none'], [$address->protocol, $address->tls]);
        $this->assertSame(1, DB::table('lobby_server_address')->count());
    }

    public function test_the_add_form_takes_the_first_addresss_connection_settings(): void
    {
        $this->signedIn()->post('/moderation/lobby-servers', [
            'label' => 'Beyond All Reason', 'host' => self::BAR, 'port' => '443', 'slug' => '', 'protocol' => 'tachyon', 'tls' => 'direct', 'self_signed' => '1',
        ])->assertSessionHas('lobbyServersState.ok', true);

        $address = DB::table('lobby_server_address')->first();
        $this->assertSame(['tachyon', 'direct', true], [$address->protocol, $address->tls, (bool) $address->self_signed]);
    }

    public function test_the_unknown_address_shortcuts_take_connection_settings(): void
    {
        $this->server('Spring', self::SPRING, 'spring');
        $this->replay(1, 'unknown.example', 'Zero-K', null);

        $page = $this->signedIn()->get('/moderation/lobby-servers')->assertOk();
        $this->assertSame(2, substr_count($page->getContent(), 'Self-signed certificate<span class="sr-only"> for unknown.example:8200')
            + substr_count($page->getContent(), 'Self-signed certificate<span class="sr-only"> for the new server at unknown.example:8200'));

        $this->signedIn()->post('/moderation/lobby-servers', [
            'label' => 'Unknown', 'host' => 'unknown.example', 'port' => '8200', 'slug' => '', 'protocol' => 'tachyon', 'tls' => 'direct',
        ])->assertSessionHas('lobbyServersState.ok', true);
        $this->assertSame(['tachyon', 'direct'], [DB::table('lobby_server_address')->where('host', 'unknown.example')->value('protocol'),
            DB::table('lobby_server_address')->where('host', 'unknown.example')->value('tls')]);
    }

    public function test_the_page_shows_the_self_signed_note_only_beside_a_tls_setting(): void
    {
        $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->connection((int) DB::table('lobby_server')->value('id'), self::BAR, 8200, ['self_signed' => '1']);
        $this->get('/servers/bar')->assertOk()->assertDontSeeText('self-signed certificate');

        $this->connection((int) DB::table('lobby_server')->value('id'), self::BAR, 8200, ['tls' => 'none', 'self_signed' => '1']);
        $this->get('/servers/bar')->assertOk()->assertDontSeeText('self-signed certificate');

        $this->connection((int) DB::table('lobby_server')->value('id'), self::BAR, 8200, ['tls' => 'stls', 'self_signed' => '1']);
        $this->get('/servers/bar')->assertOk()->assertSeeText('self-signed certificate');
    }

    public function test_a_field_the_hub_cannot_use_is_refused_and_changes_nothing(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');

        foreach ([
            ['label' => ''],
            ['label' => str_repeat('a', 101)],
            ['description' => str_repeat('a', 4001)],
            ['website' => 'javascript:alert(1)'],
            ['website' => 'example.com'],
            ['website' => 'https://'.str_repeat('a', 512).'.example'],
            ['discord' => 'https://example.com/invite'],
            ['discord' => 'http://discord.gg/abc'],
            ['website' => ['https://example.com']],
        ] as $bad) {
            $this->save($id, $bad)->assertSessionHas('lobbyServersState.ok', false);
        }

        $row = DB::table('lobby_server')->where('id', $id)->first();
        $this->assertSame(['BAR', null], [$row->label, $row->website]);
    }

    public function test_a_moderator_uploads_and_removes_the_pictures(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');
        $path = '/moderation/lobby-servers/'.$id.'/image';

        $this->signedIn()->post($path, ['kind' => 'logo', 'image' => self::png()])->assertSessionHas('lobbyServersState.ok', true);
        $this->signedIn()->post($path, ['kind' => 'banner', 'image' => self::png(8, 2)])->assertSessionHas('lobbyServersState.ok', true);
        $row = DB::table('lobby_server')->where('id', $id)->first();
        $icon = '/assets/lobby-servers/'.$id.'/icon/'.$row->icon_hash;
        $banner = '/assets/lobby-servers/'.$id.'/banner/'.$row->banner_hash;

        $this->get('/servers/bar')->assertSee('src="'.$icon.'"', false)->assertSee('src="'.$banner.'"', false);
        $this->get('/servers')->assertSee('src="'.$icon.'"', false);
        $this->get($icon)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/assets/lobby-servers/'.$id.'/icon/'.str_repeat('0', 64))->assertNotFound();
        $this->get('/assets/lobby-servers/'.$id.'/banner/'.$row->icon_hash)->assertNotFound();

        // The daily sweep keeps what a server names.
        $unclaimed = StagedStorage::unclaimed(100);
        $this->assertSame([], $unclaimed);

        $this->signedIn()->post($path.'/remove', ['kind' => 'logo'])->assertSessionHas('lobbyServersState.ok', true);
        $this->get($icon)->assertNotFound();
        $this->assertNull(StagedObjects::download((string) $row->icon_path));

        $this->assertTrue(LobbyServers::delete($id));
        $this->assertNull(StagedObjects::download((string) $row->banner_path));
    }

    public function test_a_picture_whose_path_is_being_deleted_is_refused(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');
        $url = '/moderation/lobby-servers/'.$id.'/image';

        foreach (['logo' => 'icon', 'banner' => 'banner'] as $kind => $column) {
            $path = 'lobby-servers/'.$id.'/'.$column.'.png';
            DB::table('staged_object_deletion')->insert(['path' => $path, 'reserved_at' => '2026-11-20 10:00:00.000000']);

            $this->signedIn()->post($url, ['kind' => $kind, 'image' => self::png()])
                ->assertSessionHas('lobbyServersState.ok', false)
                ->assertSessionHas('lobbyServersState.message', ImageUpload::UPLOAD_MESSAGES['notSaved']);
            $this->assertNull(DB::table('lobby_server')->where('id', $id)->value($column.'_path'));

            DB::table('staged_object_deletion')->delete();
            $this->signedIn()->post($url, ['kind' => $kind, 'image' => self::png()])->assertSessionHas('lobbyServersState.ok', true);
            $this->assertSame($path, DB::table('lobby_server')->where('id', $id)->value($column.'_path'));
        }
    }

    public function test_a_picture_that_is_not_one_is_refused(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');
        $path = '/moderation/lobby-servers/'.$id.'/image';

        $this->signedIn()->post($path, ['kind' => 'logo', 'image' => UploadedFile::fake()->createWithContent('a.png', 'not a picture')])
            ->assertSessionHas('lobbyServersState.ok', false);
        $this->signedIn()->post($path, ['kind' => 'card', 'image' => self::png()])->assertSessionHas('lobbyServersState.ok', false);
        $this->signedIn()->post($path, ['kind' => 'logo'])->assertSessionHas('lobbyServersState.ok', false);

        $this->assertSame(0, DB::table('staged_object')->count());
    }

    public function test_the_api_gives_each_listed_server_with_its_branding_addresses_and_games(): void
    {
        $bar = $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->assertNull(LobbyServers::addAddress($bar, 'alt.beyondallreason.info', 8201));
        $this->save($bar, [
            'description' => 'The main server.', 'website' => 'https://www.beyondallreason.info/', 'discord' => 'https://discord.gg/beyond-all-reason',
        ])->assertSessionHas('lobbyServersState.ok', true);
        $this->signedIn()->post('/moderation/lobby-servers/'.$bar.'/map-service', ['map_service_url' => 'http://51.81.81.166:8090/find'])
            ->assertSessionHas('lobbyServersState.ok', true);
        foreach ([[self::BAR, 8200], ['alt.beyondallreason.info', 8201]] as [$host, $port]) {
            $this->connection($bar, $host, $port, ['protocol' => 'tasserver', 'tls' => 'stls', 'self_signed' => '1'])->assertSessionHas('lobbyServersState.ok', true);
        }
        foreach (['logo', 'banner'] as $kind) {
            $this->signedIn()->post('/moderation/lobby-servers/'.$bar.'/image', ['kind' => $kind, 'image' => self::png()])
                ->assertSessionHas('lobbyServersState.ok', true);
        }
        $this->replay(1, self::BAR, 'Zero-K', null);
        $this->replay(2, self::BAR, 'Beyond All Reason', null);
        $this->replay(3, self::BAR, 'Beyond All Reason', null);
        $this->replay(4, self::BAR, 'Removed Game', null, 'removed');
        DB::table('game')->insert(['id' => '00000000-0000-0000-0000-000000000001', 'shortname' => 'BYAR', 'display_name' => 'Beyond All Reason',
            'links' => '{}', 'conquest_factions' => '[]', 'created_at' => '2026-11-30 12:00:00.000000', 'updated_at' => '2026-11-30 12:00:00.000000']);
        $hash = DB::table('lobby_server')->where('id', $bar)->value('icon_hash');

        $response = $this->getJson('/api/v1/lobby-servers')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=60, public, s-maxage=60')
            ->assertHeader('Access-Control-Allow-Origin', '*');

        $address = ['protocol' => 'tasserver', 'tls' => 'stls', 'self_signed' => true];
        $this->assertSame([
            'format' => 'coilbox-hub-lobby-servers',
            'version' => 1,
            'servers' => [[
                'slug' => 'bar',
                'name' => 'Beyond All Reason',
                'description' => 'The main server.',
                'website' => 'https://www.beyondallreason.info/',
                'discord' => 'https://discord.gg/beyond-all-reason',
                'map_service_url' => 'http://51.81.81.166:8090/find',
                'page' => 'https://hub.test/servers/bar',
                'icon' => 'https://hub.test/assets/lobby-servers/'.$bar.'/icon/'.$hash,
                'banner' => 'https://hub.test/assets/lobby-servers/'.$bar.'/banner/'.$hash,
                'addresses' => [
                    ['host' => 'alt.beyondallreason.info', 'port' => 8201] + $address,
                    ['host' => self::BAR, 'port' => 8200] + $address,
                ],
                'games' => [
                    ['name' => 'Beyond All Reason', 'shortname' => 'BYAR'],
                    ['name' => 'Zero-K', 'shortname' => null],
                ],
            ]],
        ], $response->json());
    }

    public function test_the_api_gives_null_for_what_nobody_has_set(): void
    {
        $this->server('Spring', self::SPRING, 'spring');

        $this->getJson('/api/v1/lobby-servers')->assertOk()->assertJsonPath('servers.0', [
            'slug' => 'spring', 'name' => 'Spring', 'description' => null, 'website' => null, 'discord' => null, 'map_service_url' => null,
            'page' => 'https://hub.test/servers/spring', 'icon' => null, 'banner' => null,
            'addresses' => [['host' => self::SPRING, 'port' => 8200, 'protocol' => null, 'tls' => null, 'self_signed' => false]],
            'games' => [],
        ]);
    }

    public function test_the_map_service_takes_only_an_http_or_https_address_or_nothing(): void
    {
        $id = $this->server('Beyond All Reason', self::BAR, 'bar');
        $post = fn (mixed $url) => $this->signedIn()->post('/moderation/lobby-servers/'.$id.'/map-service', ['map_service_url' => $url]);
        $stored = fn () => DB::table('lobby_server')->where('id', $id)->value('map_service_url');

        $post('https://maps.example.org/find')->assertSessionHas('lobbyServersState.ok', true);
        $this->assertSame('https://maps.example.org/find', $stored());

        foreach (['ftp://example.com', 'javascript:alert(1)', 'maps.example.org/find', 'https://'.str_repeat('a', 520).'.example', ['https://x.example']] as $bad) {
            $post($bad)->assertSessionHas('lobbyServersState.ok', false);
            $this->assertSame('https://maps.example.org/find', $stored());
        }

        $post('')->assertSessionHas('lobbyServersState.ok', true);
        $this->assertNull($stored());
        $this->getJson('/api/v1/lobby-servers')->assertJsonPath('servers.0.map_service_url', null);
    }

    public function test_the_map_service_form_shows_the_saved_address_and_the_server_edit_form_leaves_it_alone(): void
    {
        $id = $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->signedIn()->post('/moderation/lobby-servers/'.$id.'/map-service', ['map_service_url' => 'http://51.81.81.166:8090/find']);

        $this->signedIn()->get('/moderation/lobby-servers/'.$id)->assertOk()->assertSee('value="http://51.81.81.166:8090/find"', false);
        $this->save($id, ['map_service_url' => 'https://elsewhere.example/find'])->assertSessionHas('lobbyServersState.ok', true);
        $this->assertSame('http://51.81.81.166:8090/find', DB::table('lobby_server')->where('id', $id)->value('map_service_url'));
    }

    /**
     * The fields a browser would send from the Details form of a drawn page.
     *
     * @return array<string, string>
     */
    private function detailsForm(TestResponse $page, int $id): array
    {
        $html = new \DOMDocument;
        @$html->loadHTML($page->assertOk()->getContent());
        $xpath = new \DOMXPath($html);
        $form = '//form[@action="/moderation/lobby-servers/'.$id.'"]';
        $fields = [];
        foreach ($xpath->query($form.'//input[@name][not(@type="checkbox") or @checked]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
        foreach ($xpath->query($form.'//textarea[@name]') as $area) {
            $fields[$area->getAttribute('name')] = $area->textContent;
        }

        return $fields;
    }

    public function test_a_refused_map_service_address_leaves_the_listed_box_ticked(): void
    {
        $id = $this->server('Beyond All Reason', self::BAR, 'bar');
        $page = '/moderation/lobby-servers/'.$id;
        $this->signedIn()->post($page.'/map-service', ['map_service_url' => 'ftp://example.com'])
            ->assertSessionHas('lobbyServersState.ok', false);

        $fields = $this->detailsForm($this->signedIn()->get($page), $id);
        $this->signedIn()->post($page, $fields)->assertSessionHas('lobbyServersState.ok', true);

        $this->assertTrue((bool) DB::table('lobby_server')->where('id', $id)->value('listed'));
    }

    public function test_a_refused_details_form_keeps_the_listed_box_unticked(): void
    {
        $id = $this->server('Beyond All Reason', self::BAR, 'bar');
        $page = '/moderation/lobby-servers/'.$id;

        // An empty name arrives as null, which must still count as the Details form.
        foreach (['', 'Beyond All Reason'] as $label) {
            $this->save($id, ['label' => $label, 'website' => 'example.com', 'listed' => null])
                ->assertSessionHas('lobbyServersState.ok', false);

            $this->assertArrayNotHasKey('listed', $this->detailsForm($this->signedIn()->get($page), $id));
        }
    }

    public function test_the_api_leaves_out_unlisted_servers_and_servers_with_no_address_name(): void
    {
        $bar = $this->server('Beyond All Reason', self::BAR, 'bar');
        $this->server('Spring', self::SPRING, 'spring');
        $this->server('Nameless', 'nameless.example', null);

        $this->getJson('/api/v1/lobby-servers')->assertJsonPath('servers.*.slug', ['bar', 'spring']);
        $this->save($bar, ['listed' => null])->assertSessionHas('lobbyServersState.ok', true);
        $this->getJson('/api/v1/lobby-servers')->assertJsonPath('servers.*.slug', ['spring']);
    }

    public function test_the_api_answers_an_empty_list_when_no_server_is_listed(): void
    {
        $this->getJson('/api/v1/lobby-servers')->assertOk()->assertExactJson(['format' => 'coilbox-hub-lobby-servers', 'version' => 1, 'servers' => []]);
        $this->options('/api/v1/lobby-servers')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_the_api_says_when_the_servers_cannot_be_read(): void
    {
        // Not by dropping a table, which MariaDB cannot roll back after the test.
        DB::connection()->beforeExecuting(function (string $sql, array $bindings, Connection $connection) {
            if (str_contains($sql, 'lobby_server')) {
                throw new QueryException((string) $connection->getName(), $sql, $bindings, new \PDOException('gone'));
            }
        });

        $this->getJson('/api/v1/lobby-servers')->assertStatus(503)->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['error' => 'The lobby servers could not be read just now.']);
    }

    public function test_the_developers_page_describes_the_api(): void
    {
        $this->get('/developers')->assertOk()->assertSee('id="lobby-servers"', false)
            ->assertSeeText('GET /api/v1/lobby-servers')->assertSeeText('coilbox-hub-lobby-servers')->assertSeeText('servers[].addresses[].self_signed');
    }

    public function test_a_stranger_cannot_see_or_change_a_server_s_fields(): void
    {
        $id = $this->server('BAR', self::BAR, 'bar');
        DB::table('user_capability')->delete();

        $this->signedIn()->get('/moderation/lobby-servers/'.$id)->assertNotFound();
        $this->save($id)->assertSessionMissing('lobbyServersState');
        $this->signedIn()->post('/moderation/lobby-servers/'.$id.'/image', ['kind' => 'logo', 'image' => self::png()])->assertSessionMissing('lobbyServersState');
        $this->signedIn()->post('/moderation/lobby-servers/'.$id.'/image/remove', ['kind' => 'logo'])->assertSessionMissing('lobbyServersState');

        $this->assertSame('BAR', DB::table('lobby_server')->value('label'));
        $this->assertSame(0, DB::table('staged_object')->count());
    }
}
