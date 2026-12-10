<?php

namespace Tests\Feature\Games;

use App\Domain\Games\GameWrites;
use Closure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * Who may write to a game (#1001), path by path. These are the rules
 * Postgres's policies held: a stranger changes nothing, and the owner and a
 * moderator change what an owner may.
 */
class GameWriteRulesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    private const MODERATOR = 'cccccccc-cccc-cccc-cccc-cccccccccccc';

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAAPoAAAD6AG1e1JrAAAAEklEQVQImWMQqTghUnGCAUIBACJuBVHwJsa1AAAAAElFTkSuQmCC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Storage::fake('staged');
        $this->seedCatalogue();
        DB::table('game')->where('id', self::GAME)->update(['logo_path' => 'games/BA/logo.png', 'logo_hash' => 'h', 'logo_staged_tier' => 'bucket']);
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    /**
     * Each write path: where it posts, what it sends, and whether its write
     * landed.
     *
     * @return array<string, array{string, Closure(): array<string, mixed>, Closure(): bool}>
     */
    public static function writes(): array
    {
        $game = fn () => DB::table('game')->where('id', self::GAME)->first();

        return [
            'the words' => ['/games/BA/edit/details', fn () => ['display_name' => 'Changed', 'description' => 'Words', 'label' => [], 'url' => []],
                fn () => $game()->display_name === 'Changed'],
            'the conquest factions' => ['/games/BA/edit/factions', fn () => ['factions' => '[{"name":"Core"}]'],
                fn () => str_contains((string) $game()->conquest_factions, 'Core')],
            "a side's words" => ['/games/BA/edit/faction-text', fn () => ['faction_key' => 'arm', 'faction_tagline' => 'Tagged', 'faction_description' => ''],
                fn () => DB::table('game_faction')->where('id', 1)->value('tagline') === 'Tagged'],
            'the download sources' => ['/games/BA/edit/downloads', fn () => ['downloads' => '[{"kind":"rapid","value":"ba:test","asset":"","filename":""}]'],
                fn () => DB::table('game_download_source')->where('game_id', self::GAME)->pluck('value')->all() === ['ba:test']],
            "a unit's snippet" => ['/games/BA/edit/snippet', fn () => ['unit_name' => 'armcom', 'snippet' => 'Snipped'],
                fn () => DB::table('game_unit')->where('id', 1)->value('snippet') === 'Snipped'],
            'a picture upload' => ['/games/BA/edit/image', fn () => ['kind' => 'banner', 'image' => UploadedFile::fake()->createWithContent('banner.png', base64_decode(self::PNG))],
                fn () => $game()->banner_path !== null],
            'a picture removal' => ['/games/BA/edit/image/remove', fn () => ['kind' => 'logo'],
                fn () => $game()->logo_path === null],
            'hiding the game' => ['/games/BA/edit/visibility', fn () => ['hidden' => 'true'],
                fn () => $game()->hidden_at !== null],
            'hiding a release' => ['/games/BA/edit/version-visibility', fn () => ['version' => '1.0', 'hidden' => 'true'],
                fn () => DB::table('game_version')->where('id', 1)->value('hidden_at') !== null],
        ];
    }

    #[DataProvider('writes')]
    public function test_a_stranger_is_refused(string $path, Closure $form, Closure $landed): void
    {
        $this->signedInAs(self::STRANGER, 'aal2')->post($path, $form())->assertRedirect();

        $this->assertFalse($landed());
    }

    #[DataProvider('writes')]
    public function test_the_owner_writes(string $path, Closure $form, Closure $landed): void
    {
        $this->signedInAs(self::OWNER, 'aal2')->post($path, $form())->assertRedirect();

        $this->assertTrue($landed());
    }

    #[DataProvider('writes')]
    public function test_a_moderator_writes(string $path, Closure $form, Closure $landed): void
    {
        DB::table('game')->where('id', self::GAME)->update(['owner_user_id' => null]);

        $this->signedInAs(self::MODERATOR, 'aal2')->post($path, $form())->assertRedirect();

        $this->assertTrue($landed());
    }

    public function test_featuring_and_deciding_who_owns_a_game_are_for_moderators_only(): void
    {
        DB::table('game_ownership_request')->insert(['id' => 1, 'game_id' => self::GAME, 'requested_by' => self::STRANGER, 'requested_by_name' => 'Visitor', 'state' => 'open', 'created_at' => '2026-10-01 10:00:00.000000']);
        foreach ([self::STRANGER, self::OWNER] as $refused) {
            $this->signedInAs($refused, 'aal2')->post('/moderation/games/feature', ['shortname' => 'BA', 'featured' => 'true']);
            $this->signedInAs($refused, 'aal2')->post('/moderation/ownership/decide', ['kind' => 'game', 'request_id' => '1', 'approve' => 'true']);
        }
        $this->assertNull(DB::table('game')->where('id', self::GAME)->value('featured_at'));
        $this->assertSame(self::OWNER, DB::table('game')->where('id', self::GAME)->value('owner_user_id'));

        $this->signedInAs(self::MODERATOR, 'aal2')->post('/moderation/games/feature', ['shortname' => 'BA', 'featured' => 'true']);
        $this->signedInAs(self::MODERATOR, 'aal2')->post('/moderation/ownership/decide', ['kind' => 'game', 'request_id' => '1', 'approve' => 'true']);
        $this->assertNotNull(DB::table('game')->where('id', self::GAME)->value('featured_at'));
        $this->assertSame(self::STRANGER, DB::table('game')->where('id', self::GAME)->value('owner_user_id'));
    }

    public function test_an_ownership_ask_is_always_the_visitors_own(): void
    {
        DB::table('profile')->insert(['user_id' => self::STRANGER, 'display_name' => 'Requester', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);

        $this->signedInAs(self::STRANGER, 'aal2')->post('/games/BA/ownership', ['note' => 'mine', 'requested_by' => self::OWNER])
            ->assertSessionHas('gameOwnership', 'sent');

        $this->assertSame([['requested_by' => self::STRANGER, 'requested_by_name' => 'Requester', 'state' => 'open']],
            DB::table('game_ownership_request')->get(['requested_by', 'requested_by_name', 'state'])->map(fn ($row) => (array) $row)->all());
    }

    public function test_a_column_an_owner_may_not_change_is_refused_before_any_write(): void
    {
        $this->expectException(InvalidArgumentException::class);

        try {
            GameWrites::update('game', ['id' => self::GAME, 'moderator' => true], self::MODERATOR, [], ['owner_user_id' => self::STRANGER]);
        } finally {
            $this->assertSame(self::OWNER, DB::table('game')->where('id', self::GAME)->value('owner_user_id'));
        }
    }
}
