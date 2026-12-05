<?php

namespace Tests\Feature\Games;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * Who may send a game's art, and what reaches the staged picture disk and the
 * game row. Game BA is owned by `OWNER`, and `MODERATOR` holds the moderator
 * capability.
 */
class GameBrandingTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    private const MODERATOR = 'cccccccc-cccc-cccc-cccc-cccccccccccc';

    /** 2x2, 8 bit RGB, the same frozen encoder output the Next test uses. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAAPoAAAD6AG1e1JrAAAAEklEQVQImWMQqTghUnGCAUIBACJuBVHwJsa1AAAAAElFTkSuQmCC';

    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('staged');
        DB::table('game')->insert($this->gameRow(self::GAME, 'BA', ['owner_user_id' => self::OWNER]));
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    private function as(string $visitor): void
    {
        $this->token = $this->hubToken($visitor);
    }

    private function send(string $kind = 'logo', ?string $bytes = null)
    {
        $file = UploadedFile::fake()->createWithContent($kind.'.png', $bytes ?? base64_decode(self::PNG));

        return $this->post('/api/v1/games/branding', ['shortname' => 'BA', 'kind' => $kind, 'file' => $file], ['Authorization' => 'Bearer '.$this->token, 'Accept' => 'application/json']);
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame([], Storage::disk('staged')->allFiles());
        $this->assertNull(DB::table('game')->where('id', self::GAME)->value('logo_path'));
        $this->assertNull(DB::table('game')->where('id', self::GAME)->value('card_path'));
    }

    public function test_an_account_that_is_neither_owner_nor_moderator_is_refused_and_writes_nothing(): void
    {
        $this->as(self::STRANGER);

        $this->send()->assertForbidden()->assertJsonPath('error', "Only the game's owner or a moderator may send its art.");
        $this->assertNothingWritten();
    }

    public function test_a_moderator_who_does_not_own_the_game_stores_its_logo_in_the_bucket(): void
    {
        $this->as(self::MODERATOR);

        $this->send()->assertOk()->assertJsonPath('outcome', 'stored')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(base64_decode(self::PNG), Storage::disk('staged')->get('games/BA/logo.png'));
        $game = DB::table('game')->where('id', self::GAME)->first();
        $this->assertSame('games/BA/logo.png', $game->logo_path);
        $this->assertSame('bucket', $game->logo_staged_tier);
        $this->assertSame(hash('sha256', base64_decode(self::PNG)), $game->logo_hash);
    }

    public function test_the_owner_stores_their_own_games_logo(): void
    {
        $this->as(self::OWNER);

        $this->send()->assertOk();
        $this->assertSame(base64_decode(self::PNG), Storage::disk('staged')->get('games/BA/logo.png'));
    }

    public function test_card_art_writes_the_card_columns(): void
    {
        $this->as(self::OWNER);

        $this->send('card')->assertOk()->assertJsonPath('kind', 'card');
        $game = DB::table('game')->where('id', self::GAME)->first();
        $this->assertSame('games/BA/card.png', $game->card_path);
        $this->assertSame('bucket', $game->card_staged_tier);
        $this->assertSame(hash('sha256', base64_decode(self::PNG)), $game->card_hash);
        $this->assertNull($game->logo_path);
        $this->assertNull($game->banner_path);
    }

    public function test_the_same_bytes_again_write_nothing(): void
    {
        $this->as(self::OWNER);
        $this->send()->assertOk()->assertJsonPath('outcome', 'stored');
        $updated = DB::table('game')->where('id', self::GAME)->value('updated_at');
        Storage::disk('staged')->delete('games/BA/logo.png');

        $this->send()->assertOk()->assertJsonPath('outcome', 'unchanged');
        $this->assertSame([], Storage::disk('staged')->allFiles());
        $this->assertSame($updated, DB::table('game')->where('id', self::GAME)->value('updated_at'));
    }

    public function test_bytes_that_are_not_a_picture_are_refused_before_any_write(): void
    {
        $this->as(self::OWNER);

        $this->send('logo', 'not a png')->assertStatus(400)->assertJsonPath('error', 'The "file" part must be a PNG or WebP the hub can measure.');
        $this->assertNothingWritten();
    }

    public function test_bad_fields_are_refused(): void
    {
        $this->as(self::OWNER);

        $this->send('poster')->assertStatus(400)->assertJsonPath('error', 'The "kind" part must be one of logo, banner, card.');
        $this->post('/api/v1/games/branding', ['shortname' => 'BA', 'kind' => 'logo'], ['Authorization' => 'Bearer '.$this->token])
            ->assertStatus(400)->assertJsonPath('error', 'The "file" part is required and must carry the encoded bytes.');
        $this->call('POST', '/api/v1/games/branding', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'application/json'], '{}')
            ->assertStatus(415);
    }

    public function test_a_picture_past_the_cap_is_a_413(): void
    {
        $this->as(self::OWNER);

        $this->send('logo', str_repeat('x', 512 * 1024 + 1))->assertStatus(413);
    }

    public function test_no_token_is_a_401(): void
    {
        $this->post('/api/v1/games/branding', ['shortname' => 'BA', 'kind' => 'logo'])->assertUnauthorized();
        $this->assertSame([], Storage::disk('staged')->allFiles());
    }
}
