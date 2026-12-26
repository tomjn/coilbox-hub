<?php

namespace Tests\Feature\Replays;

use App\Domain\Moderation\Orphans;
use App\Domain\Replays\LobbyServers;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Moderation\ModerationTestCase;

/** Claiming a lobby server's page, a moderator's answer, and what the owner may change (#809). */
class LobbyServerOwnershipTest extends ModerationTestCase
{
    private const RUNNER = 'dddddddd-0000-4000-8000-00000000000a';

    private const STRANGER = 'dddddddd-0000-4000-8000-00000000000b';

    private const PAGE = '/servers/bar';

    /** A 2 by 2 PNG. */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAAPoAAAD6AG1e1JrAAAAEklEQVQImWMQqTghUnGCAUIBACJuBVHwJsa1AAAAAElFTkSuQmCC';

    /** Everything an owner may write, filled in. */
    private const BRANDING = [
        'label' => 'BAR official', 'description' => 'The main server.', 'website' => 'https://www.beyondallreason.info/',
        'discord' => 'https://discord.gg/bar', 'listed' => '1',
    ];

    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://hub.test',
        ]);
        Storage::fake('staged');
        $this->assertSame([], LobbyServers::add(['label' => 'Beyond All Reason', 'host' => 'server4.beyondallreason.info', 'port' => 8200], self::MODERATOR)['errors']);
        $this->id = (int) DB::table('lobby_server')->value('id');
        $this->assertNull(LobbyServers::setSlug($this->id, 'bar'));
        DB::table('lobby_server_address')->where('lobby_server_id', $this->id)->update(['protocol' => 'tachyon', 'tls' => 'direct', 'self_signed' => true]);
        foreach ([self::RUNNER => 'Runner', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    private function row(): object
    {
        return DB::table('lobby_server')->where('id', $this->id)->first();
    }

    private function address(): object
    {
        return DB::table('lobby_server_address')->where('lobby_server_id', $this->id)->first();
    }

    /** @return array<string, mixed> */
    private function everything(): array
    {
        return [
            'server' => (array) $this->row(),
            'addresses' => DB::table('lobby_server_address')->orderBy('id')->get()->map(fn ($a) => (array) $a)->all(),
        ];
    }

    private function ask(string $userId, string $note = 'I run it.'): void
    {
        $this->signedInAs($userId)->post(self::PAGE.'/ownership', ['note' => $note])->assertRedirect(self::PAGE);
    }

    private function decide(string $userId, bool $approve, string $as = self::MODERATOR): void
    {
        $id = (int) DB::table('lobby_server_ownership_request')->where('requested_by', $userId)->where('state', 'open')->value('id');
        $this->signedInAs($as)->post('/moderation/ownership/decide', ['kind' => 'server', 'request_id' => (string) $id, 'approve' => $approve ? 'true' : 'false'])
            ->assertRedirect('/moderation/ownership');
    }

    /** Every owner route, each refused to this account. */
    private function assertRefused(string $userId): void
    {
        $this->signedInAs($userId)->get(self::PAGE.'/edit')->assertForbidden();
        $this->signedInAs($userId)->post(self::PAGE.'/edit', self::BRANDING)->assertForbidden();
        $this->signedInAs($userId)->post(self::PAGE.'/image', ['kind' => 'logo', 'image' => UploadedFile::fake()->createWithContent('a.png', base64_decode(self::PNG_BASE64))])->assertForbidden();
        $this->signedInAs($userId)->post(self::PAGE.'/image/remove', ['kind' => 'logo'])->assertForbidden();
    }

    public function test_the_page_offers_the_request_to_signed_in_visitors_and_the_edit_to_the_owner(): void
    {
        $this->get(self::PAGE)->assertOk()->assertDontSee('Request ownership of this server')->assertDontSee('Edit server page');
        $this->signedInAs(self::STRANGER)->get(self::PAGE)->assertOk()->assertSee('Request ownership of this server')->assertDontSee('Edit server page');
        DB::table('lobby_server')->where('id', $this->id)->update(['owner_user_id' => self::RUNNER]);
        $this->signedInAs(self::RUNNER)->get(self::PAGE)->assertOk()->assertDontSee('Request ownership of this server')
            ->assertSee('href="/servers/bar/edit"', false);
        $this->signedInAs(self::STRANGER)->get(self::PAGE)->assertOk()->assertDontSee('Edit server page');
        $this->signedInAs(self::MODERATOR)->get(self::PAGE)->assertOk()->assertSee('Edit server page');
    }

    public function test_a_request_is_filed_once_and_signed_out_visitors_are_sent_to_sign_in(): void
    {
        $this->ask(self::RUNNER);
        $this->signedInAs(self::RUNNER)->get(self::PAGE)->assertSee('Request sent. A moderator will look at it.');
        $request = DB::table('lobby_server_ownership_request')->first();
        $this->assertSame([$this->id, self::RUNNER, 'Runner', 'I run it.', 'open'],
            [(int) $request->lobby_server_id, $request->requested_by, $request->requested_by_name, $request->note, $request->state]);

        $this->ask(self::RUNNER);
        $this->signedInAs(self::RUNNER)->get(self::PAGE)->assertSee('You have already asked for this server.')->assertDontSee('Send the request');
        $this->assertSame(1, DB::table('lobby_server_ownership_request')->count());

        $this->flushSession()->post(self::PAGE.'/ownership', ['note' => 'x'])->assertRedirect('/sign-in?next='.rawurlencode(self::PAGE));
        $this->signedInAs(self::STRANGER)->post('/servers/nope/ownership')->assertNotFound();
        $this->assertSame(1, DB::table('lobby_server_ownership_request')->count());
    }

    public function test_the_queue_lists_the_request_and_approving_lets_the_owner_edit(): void
    {
        $this->ask(self::RUNNER);
        $this->signedInAs(self::MODERATOR)->get('/moderation/ownership?kind=server')->assertOk()
            ->assertSee('Lobby server: Beyond All Reason')->assertSee('Runner')->assertSee('href="/servers/bar"', false);

        $this->decide(self::RUNNER, true);

        $this->assertSame(self::RUNNER, $this->row()->owner_user_id);
        $this->assertSame('approved', DB::table('lobby_server_ownership_request')->value('state'));
        $this->signedInAs(self::RUNNER)->get(self::PAGE.'/edit')->assertOk()->assertSee('Save the server')
            ->assertDontSee('name="protocol"', false)->assertDontSee('name="tls"', false)->assertDontSee('name="self_signed"', false);
    }

    public function test_a_pending_requester_and_a_stranger_cannot_edit(): void
    {
        $before = $this->everything();
        $this->ask(self::RUNNER);

        $this->assertRefused(self::RUNNER);
        $this->assertRefused(self::STRANGER);
        $this->flushSession()->get(self::PAGE.'/edit')->assertRedirect('/sign-in?next='.rawurlencode(self::PAGE.'/edit'));
        $this->flushSession()->post(self::PAGE.'/edit', self::BRANDING)->assertRedirect('/sign-in?next='.rawurlencode(self::PAGE.'/edit'));

        $this->assertSame($before, $this->everything());
    }

    public function test_a_declined_request_changes_nothing(): void
    {
        $this->ask(self::RUNNER);
        $before = $this->everything();

        $this->decide(self::RUNNER, false);

        $this->assertSame($before, $this->everything());
        $this->assertSame('declined', DB::table('lobby_server_ownership_request')->value('state'));
        $this->assertRefused(self::RUNNER);
        $this->assertSame($before, $this->everything());
        // A decided request cannot be decided again.
        $id = (int) DB::table('lobby_server_ownership_request')->value('id');
        $this->signedInAs(self::MODERATOR)->post('/moderation/ownership/decide', ['kind' => 'server', 'request_id' => (string) $id, 'approve' => 'true']);
        $this->assertNull($this->row()->owner_user_id);
    }

    public function test_somebody_declined_can_ask_again_and_an_owner_cannot_ask(): void
    {
        $this->ask(self::RUNNER);
        $this->decide(self::RUNNER, false);
        $this->ask(self::RUNNER);
        $this->assertSame(['declined', 'open'], DB::table('lobby_server_ownership_request')->orderBy('id')->pluck('state')->all());

        $this->decide(self::RUNNER, true);
        $this->assertSame(self::RUNNER, $this->row()->owner_user_id);
        $this->signedInAs(self::RUNNER)->post(self::PAGE.'/ownership', ['note' => 'Again.'])->assertSessionHas('serverOwnership', 'owner');
        $this->assertSame(2, DB::table('lobby_server_ownership_request')->count());
    }

    public function test_only_a_moderator_can_decide(): void
    {
        $this->ask(self::RUNNER);
        $this->decide(self::RUNNER, true, self::RUNNER);

        $this->assertNull($this->row()->owner_user_id);
        $this->assertSame('open', DB::table('lobby_server_ownership_request')->value('state'));
    }

    public function test_an_owner_saves_the_branding_and_nothing_else(): void
    {
        $this->ask(self::RUNNER);
        $this->decide(self::RUNNER, true);
        $addresses = $this->everything()['addresses'];

        $this->signedInAs(self::RUNNER)->post(self::PAGE.'/edit', self::BRANDING + [
            'protocol' => 'tasserver', 'tls' => 'none', 'self_signed' => '', 'slug' => 'mine', 'owner_user_id' => self::STRANGER,
            'host' => 'evil.example', 'port' => '1', 'addresses' => ['evil.example:1'], 'created_by' => self::STRANGER,
        ])->assertRedirect(self::PAGE.'/edit');

        $row = $this->row();
        $this->assertSame(['BAR official', 'The main server.', 'https://www.beyondallreason.info/', 'https://discord.gg/bar', true],
            [$row->label, $row->description, $row->website, $row->discord, (bool) $row->listed]);
        $this->assertSame(['bar', self::RUNNER, self::MODERATOR], [$row->slug, $row->owner_user_id, $row->created_by]);
        $this->assertSame($addresses, $this->everything()['addresses']);
        $this->signedInAs(self::RUNNER)->get(self::PAGE.'/edit')->assertSee('Server saved.');
    }

    public function test_an_owner_can_unlist_the_server_and_the_addresses_keep_their_connection_settings(): void
    {
        DB::table('lobby_server')->where('id', $this->id)->update(['owner_user_id' => self::RUNNER]);

        $this->signedInAs(self::RUNNER)->post(self::PAGE.'/edit', ['listed' => null] + self::BRANDING)->assertRedirect(self::PAGE.'/edit');

        $this->assertSame([false, 'tachyon', 'direct', true],
            [(bool) $this->row()->listed, $this->address()->protocol, $this->address()->tls, (bool) $this->address()->self_signed]);
        $this->getJson('/api/v1/lobby-servers')->assertOk()->assertJsonMissing(['slug' => 'bar']);
    }

    public function test_an_owner_is_refused_the_moderators_routes(): void
    {
        DB::table('lobby_server')->where('id', $this->id)->update(['owner_user_id' => self::RUNNER]);
        $before = $this->everything();

        $this->signedInAs(self::RUNNER)->get('/moderation/lobby-servers/'.$this->id)->assertNotFound();
        $this->signedInAs(self::RUNNER)->post('/moderation/lobby-servers/'.$this->id, self::BRANDING + ['protocol' => 'tasserver', 'tls' => 'none']);
        $this->signedInAs(self::RUNNER)->post('/moderation/lobby-servers/addresses/connection', ['id' => (string) $this->address()->id, 'protocol' => 'tasserver', 'tls' => 'none']);
        $this->signedInAs(self::RUNNER)->post('/moderation/lobby-servers/slug', ['id' => (string) $this->id, 'slug' => 'mine']);
        $this->signedInAs(self::RUNNER)->post('/moderation/lobby-servers/addresses', ['id' => (string) $this->id, 'host' => 'evil.example', 'port' => '1']);
        $this->signedInAs(self::RUNNER)->post('/moderation/lobby-servers/addresses/remove', ['id' => (string) DB::table('lobby_server_address')->value('id')]);
        $this->signedInAs(self::RUNNER)->post('/moderation/lobby-servers/delete', ['id' => (string) $this->id]);

        $this->assertSame($before, $this->everything());
    }

    public function test_an_owner_edit_is_checked_as_a_moderators_is(): void
    {
        DB::table('lobby_server')->where('id', $this->id)->update(['owner_user_id' => self::RUNNER]);

        $this->signedInAs(self::RUNNER)->post(self::PAGE.'/edit', ['discord' => 'javascript:alert(1)'] + self::BRANDING)
            ->assertRedirect(self::PAGE.'/edit')->assertSessionHas('lobbyServersState.ok', false);
        $this->signedInAs(self::RUNNER)->post(self::PAGE.'/edit', ['label' => ''] + self::BRANDING)
            ->assertRedirect(self::PAGE.'/edit')->assertSessionHas('lobbyServersState.ok', false);

        $this->assertSame(['Beyond All Reason', null], [$this->row()->label, $this->row()->discord]);
    }

    public function test_a_refused_owner_form_keeps_the_listed_box_unticked(): void
    {
        DB::table('lobby_server')->where('id', $this->id)->update(['owner_user_id' => self::RUNNER]);

        // An empty name arrives as null, which must still count as a refused form.
        foreach (['', 'Beyond All Reason'] as $label) {
            $this->signedInAs(self::RUNNER)->post(self::PAGE.'/edit', ['label' => $label, 'website' => 'example.com', 'listed' => null] + self::BRANDING)
                ->assertSessionHas('lobbyServersState.ok', false);

            $html = new \DOMDocument;
            @$html->loadHTML($this->signedInAs(self::RUNNER)->get(self::PAGE.'/edit')->assertOk()->getContent());
            $box = (new \DOMXPath($html))->query('//input[@name="listed"]');
            $this->assertSame(1, $box->length);
            $this->assertFalse($box->item(0)->hasAttribute('checked'));
        }
    }

    public function test_an_owner_uploads_and_removes_an_icon_under_the_picture_rules(): void
    {
        DB::table('lobby_server')->where('id', $this->id)->update(['owner_user_id' => self::RUNNER]);
        $png = base64_decode(self::PNG_BASE64);

        $this->signedInAs(self::RUNNER)->post(self::PAGE.'/image', ['kind' => 'logo', 'image' => UploadedFile::fake()->createWithContent('a.png', 'not a picture')]);
        $this->signedInAs(self::RUNNER)->get(self::PAGE.'/edit')->assertSee('This file is not a PNG or WebP picture.');
        $this->assertNull($this->row()->icon_path);

        $this->signedInAs(self::RUNNER)->post(self::PAGE.'/image', ['kind' => 'logo', 'image' => UploadedFile::fake()->createWithContent('a.png', $png)])
            ->assertRedirect(self::PAGE.'/edit');
        $this->assertSame(['lobby-servers/'.$this->id.'/icon.png', hash('sha256', $png)], [$this->row()->icon_path, $this->row()->icon_hash]);
        $this->assertSame([], Orphans::unclaimed());

        $this->signedInAs(self::RUNNER)->post(self::PAGE.'/image/remove', ['kind' => 'logo'])->assertRedirect(self::PAGE.'/edit');
        $this->assertNull($this->row()->icon_path);
    }

    public function test_approving_a_second_request_replaces_the_owner(): void
    {
        $this->ask(self::RUNNER);
        $this->decide(self::RUNNER, true);
        $this->ask(self::STRANGER);
        $this->decide(self::STRANGER, true);

        $this->assertSame(self::STRANGER, $this->row()->owner_user_id);
        $this->assertRefused(self::RUNNER);
    }

    public function test_removing_the_server_removes_its_requests(): void
    {
        $this->ask(self::RUNNER);

        $this->assertTrue(LobbyServers::delete($this->id));

        $this->assertSame(0, DB::table('lobby_server_ownership_request')->count());
    }
}
