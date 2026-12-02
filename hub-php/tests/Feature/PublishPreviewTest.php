<?php

namespace Tests\Feature;

use App\Domain\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** `POST /publish/preview`, which tells the form what a pasted code would publish. */
class PublishPreviewTest extends TestCase
{
    use RefreshDatabase;

    private const USER = 'user-1';

    protected function setUp(): void
    {
        parent::setUp();
        config(['hub.items_store' => 'mariadb']);
    }

    private function signedIn(string $user = self::USER): static
    {
        return $this->withSession([
            'supabase' => ['access_token' => 'access', 'refresh_token' => 'refresh', 'expires_at' => time() + 3600, 'user_id' => $user, 'aal' => 'aal1'],
            'nav' => ['id' => $user, 'name' => 'Tom', 'moderation' => 'none'],
        ]);
    }

    private function presetCode(): string
    {
        return Container::encodeCode('preset', Container::SUPPORTED_KIND_VERSIONS['preset'], (object) [
            'gameName' => 'Beyond All Reason',
            'mapName' => 'Comet Catcher Remake',
            'startPosType' => 2,
            'modOptionValues' => new \stdClass,
            'participants' => [],
        ]);
    }

    public function test_it_says_what_a_code_is_and_suggests_a_title(): void
    {
        Http::fake();

        $this->signedIn()->postJson('/publish/preview', ['code' => $this->presetCode()])
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'summary' => 'Preset for Beyond All Reason on Comet Catcher Remake',
                'kind' => 'Preset',
                'game' => 'Beyond All Reason',
                'map' => 'Comet Catcher Remake',
                'suggestedTitle' => 'Preset on Comet Catcher Remake',
            ]);
    }

    public function test_a_challenge_leads_with_its_mode_as_the_published_item_does(): void
    {
        Http::fake();
        $code = Container::encodeCode('challenge', Container::SUPPORTED_KIND_VERSIONS['challenge'], (object) [
            'mode' => 'conquest',
            'settings' => new \stdClass,
        ]);

        $this->signedIn()->postJson('/publish/preview', ['code' => $code])
            ->assertOk()
            ->assertJson(['ok' => true, 'kind' => 'Conquest challenge', 'summary' => 'Conquest challenge']);
    }

    public function test_it_reads_a_share_link(): void
    {
        Http::fake();

        $this->signedIn()->postJson('/publish/preview', ['code' => 'coilbox://import?code='.rawurlencode($this->presetCode())])
            ->assertOk()
            ->assertJson(['ok' => true, 'kind' => 'Preset']);
    }

    public function test_it_gives_the_reason_a_code_is_refused(): void
    {
        Http::fake();

        $this->signedIn()->postJson('/publish/preview', ['code' => 'nonsense'])
            ->assertOk()
            ->assertJson(['ok' => false])
            ->assertJsonPath('reason', fn (string $reason) => str_contains($reason, 'not something Coilbox made'));
    }

    public function test_a_code_that_is_not_text_gets_the_normal_refusal(): void
    {
        Http::fake();

        $this->signedIn()->postJson('/publish/preview', ['code' => ['a', 'b']])
            ->assertOk()
            ->assertJson(['ok' => false, 'reason' => 'Paste a share link or code first.']);
    }

    public function test_it_refuses_a_visitor_who_is_signed_out(): void
    {
        Http::fake();

        $this->postJson('/publish/preview', ['code' => $this->presetCode()])
            ->assertUnauthorized()
            ->assertJson(['ok' => false]);
    }

    public function test_it_writes_nothing(): void
    {
        Http::fake();
        $items = DB::table('item')->count();
        $points = DB::table('community_point')->count();

        $this->signedIn()->postJson('/publish/preview', ['code' => $this->presetCode()])->assertOk();
        $this->signedIn()->postJson('/publish/preview', ['code' => 'nonsense'])->assertOk();

        $this->assertSame($items, DB::table('item')->count());
        $this->assertSame($points, DB::table('community_point')->count());
        Http::assertNothingSent();
    }

    public function test_it_is_limited_per_account(): void
    {
        Http::fake();
        $this->signedIn();

        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/publish/preview', ['code' => 'x'])->assertOk();
        }
        $this->postJson('/publish/preview', ['code' => 'x'])
            ->assertStatus(429)
            ->assertJson(['ok' => false, 'reason' => 'Too many checks just now. You can still publish.']);

        // Another account from the same address is not held back by the first.
        $this->signedIn('user-2')->postJson('/publish/preview', ['code' => 'x'])->assertOk();
    }
}
