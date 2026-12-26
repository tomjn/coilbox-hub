<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Moderation\ModerationTestCase;

/** The moderators' "Add a server" form: a filled in port, an address name from the start and per-field errors (#833, #834). */
class LobbyServerAddFormTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const BAR = 'server4.beyondallreason.info';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->grantCapability();
    }

    /** @param array<string, mixed> $over */
    private function add(array $over = []): TestResponse
    {
        return $this->signedIn()->from('/moderation/lobby-servers')->post('/moderation/lobby-servers', $over + [
            'label' => 'Beyond All Reason', 'host' => self::BAR, 'port' => '8200',
        ]);
    }

    public function test_the_form_offers_the_port_filled_in_and_an_address_name(): void
    {
        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSee('name="port" inputmode="numeric" value="8200"', false)->assertSee('name="slug"', false);
    }

    public function test_a_moderator_adds_a_server_with_an_address_name_of_their_own(): void
    {
        $this->add(['slug' => 'bar'])->assertSessionHas('lobbyServersState.ok', true);

        $server = DB::table('lobby_server')->first();
        $this->assertSame(['Beyond All Reason', 'bar', 1], [$server->label, $server->slug, (int) $server->listed]);
        $this->assertSame([self::BAR, 8200], [DB::table('lobby_server_address')->value('host'), (int) DB::table('lobby_server_address')->value('port')]);
    }

    public function test_a_bad_port_keeps_the_other_fields_and_names_the_port(): void
    {
        $this->add(['port' => 'abc', 'slug' => 'bar'])->assertRedirect('/moderation/lobby-servers#lobby-add')
            ->assertSessionHas('lobbyServersState.ok', false)
            ->assertSessionHas('lobbyServersProblems', ['port' => 'Give a port from 1 to 65535.'])
            ->assertSessionHasInput(['label' => 'Beyond All Reason', 'host' => self::BAR, 'port' => 'abc', 'slug' => 'bar']);

        $this->assertSame(0, DB::table('lobby_server')->count());
    }

    public function test_the_page_after_a_failed_submit_fills_the_fields_in_and_marks_the_wrong_one(): void
    {
        $this->add(['port' => '99999', 'label' => 'Kept name', 'slug' => 'kept']);

        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSee('value="Kept name"', false)->assertSee('value="'.self::BAR.'"', false)->assertSee('value="99999"', false)
            ->assertSee('value="kept"', false)
            ->assertSeeText('Give a port from 1 to 65535.');
    }

    public function test_each_wrong_field_is_named(): void
    {
        $this->add(['label' => ' ', 'host' => 'not a host', 'port' => '0', 'slug' => 'Bad Name'])
            ->assertSessionHas('lobbyServersProblems', fn ($p) => array_keys($p) === ['label', 'host', 'port', 'slug']);

        $this->assertSame(0, DB::table('lobby_server')->count());
    }

    public function test_an_address_name_someone_has_is_refused_beside_the_slug_field(): void
    {
        $this->add(['slug' => 'bar'])->assertSessionHas('lobbyServersState.ok', true);

        $this->add(['host' => 'lobby.springrts.com', 'label' => 'Spring', 'slug' => 'bar'])
            ->assertSessionHas('lobbyServersProblems', ['slug' => 'bar already belongs to Beyond All Reason.']);
        $this->assertSame(1, DB::table('lobby_server')->count());
    }

    public function test_an_address_that_belongs_to_a_server_is_refused_beside_the_host_field(): void
    {
        $this->add();

        $this->add(['label' => 'Again'])->assertSessionHas('lobbyServersProblems', ['host' => self::BAR.':8200 already belongs to Beyond All Reason.']);
        $this->assertSame(1, DB::table('lobby_server')->count());
    }

    public function test_a_server_added_with_only_name_host_and_port_is_on_the_list_and_in_the_api(): void
    {
        $this->add()->assertSessionHas('lobbyServersState.ok', true)
            ->assertSessionHas('lobbyServersState.message', 'Server added. Replays sent with its address now belong to it. Its address name is beyond-all-reason.');

        $this->assertSame('beyond-all-reason', DB::table('lobby_server')->value('slug'));
        $this->get('/servers')->assertOk()->assertSee('href="/servers/beyond-all-reason"', false);
        $this->get('/servers/beyond-all-reason')->assertOk();
        $this->getJson('/api/v1/lobby-servers')->assertOk()->assertJsonPath('servers.*.slug', ['beyond-all-reason']);
    }

    public function test_a_name_that_is_taken_gets_a_number_after_it(): void
    {
        $this->add();
        $this->add(['host' => 'lobby.springrts.com']);
        $this->add(['host' => 'lobby2.springrts.com']);

        $this->assertSame(['beyond-all-reason', 'beyond-all-reason-2', 'beyond-all-reason-3'], DB::table('lobby_server')->orderBy('id')->pluck('slug')->all());
    }

    public function test_a_long_name_is_cut_to_forty_characters_without_a_trailing_hyphen(): void
    {
        // Cut at 40 characters the slug would end in a hyphen.
        $this->add(['label' => 'Aaaaaaaaaa Bbbbbbbbbb Cccccccccc Dddddd Eeee']);

        $this->assertSame('aaaaaaaaaa-bbbbbbbbbb-cccccccccc-dddddd', DB::table('lobby_server')->value('slug'));
    }

    public function test_a_number_after_a_long_name_still_fits_in_forty_characters(): void
    {
        $label = 'The very long name of a lobby server that goes on and on';
        $this->add(['label' => $label]);
        $this->add(['label' => $label, 'host' => 'lobby.springrts.com']);

        $slugs = DB::table('lobby_server')->orderBy('id')->pluck('slug')->all();
        $this->assertSame(['the-very-long-name-of-a-lobby-server-tha', 'the-very-long-name-of-a-lobby-server-t-2'], $slugs);
        $this->assertSame([40, 40], array_map('strlen', $slugs));
    }

    public function test_a_name_with_no_letters_or_digits_takes_its_address_name_from_the_host(): void
    {
        $this->add(['label' => '***']);

        $this->assertSame('server4-beyondallreason-info', DB::table('lobby_server')->value('slug'));
    }

    public function test_a_server_without_an_address_name_is_marked_on_the_moderation_page(): void
    {
        $this->assertSame([], LobbyServers::add(['label' => 'Nameless', 'host' => self::BAR, 'port' => 8200], self::MODERATOR)['errors']);
        $this->assertSame([], LobbyServers::add(['label' => 'Named', 'host' => 'lobby.springrts.com', 'port' => 8200], self::MODERATOR)['errors']);
        LobbyServers::setSlug((int) DB::table('lobby_server')->where('label', 'Named')->value('id'), 'named');

        $page = $this->signedIn()->get('/moderation/lobby-servers')->assertOk();
        $page->assertSeeText('No address name. Nameless is missing from the servers list and the API until it has one.');
        $page->assertDontSeeText('Named is missing');
    }

    public function test_a_moderator_gives_every_server_without_an_address_name_one_from_its_name(): void
    {
        $this->assertSame([], LobbyServers::add(['label' => 'Nameless', 'host' => self::BAR, 'port' => 8200], self::MODERATOR)['errors']);
        $this->assertSame([], LobbyServers::add(['label' => 'Nameless', 'host' => 'lobby.springrts.com', 'port' => 8200], self::MODERATOR)['errors']);
        $this->assertSame([], LobbyServers::add(['label' => 'Kept', 'host' => 'lobby2.springrts.com', 'port' => 8200], self::MODERATOR)['errors']);
        LobbyServers::setSlug((int) DB::table('lobby_server')->where('label', 'Kept')->value('id'), 'mine');

        $this->signedIn()->post('/moderation/lobby-servers/slugs')->assertSessionHas('lobbyServersState.ok', true);

        $this->assertSame(['nameless', 'nameless-2', 'mine'], DB::table('lobby_server')->orderBy('id')->pluck('slug')->all());
    }

    public function test_a_stranger_cannot_add_a_server_with_the_new_fields(): void
    {
        DB::table('user_capability')->delete();

        $this->signedIn()->from('/elsewhere')->post('/moderation/lobby-servers', ['label' => 'Mine', 'host' => self::BAR, 'port' => '8200', 'slug' => 'mine'])
            ->assertRedirect('/elsewhere');
        $this->signedIn()->from('/elsewhere')->post('/moderation/lobby-servers/slugs')->assertRedirect('/elsewhere');

        $this->assertSame(0, DB::table('lobby_server')->count());
    }
}
