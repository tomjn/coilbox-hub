<?php

namespace Tests\Feature\Moderation;

use App\Domain\Moderation\GameDecisions;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Concerns\SeedsModerationRows;

/**
 * The authors page and the games queue, with their writes.
 */
class AuthorsAndGamesTest extends ModerationTestCase
{
    use SeedsGameCatalogue;
    use SeedsModerationRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantCapability();
    }

    /** One map credited to each raw name, so each name's key counts a map. */
    private function credit(string $id, string $raw, string $key): void
    {
        $this->moderationMap($id, 'Map '.$id, 'map-'.$id);
        DB::table('map_author')->insert(['map_id' => $id, 'credit_index' => 0, 'raw' => $raw, 'key' => $key]);
    }

    private function authors(): void
    {
        foreach (['m1', 'm2', 'm3'] as $id) {
            $this->credit($id, 'Beherith', 'beherith');
        }
        $this->credit('m4', 'bherith', 'bherith');
        DB::table('author_alias')->insert(['from_key' => 'original from beherith', 'to_key' => 'beherith', 'note' => 'Same person', 'set_at' => '2026-08-19 10:00:00.000000']);
    }

    public function test_ticked_keys_open_the_merge_form_with_the_busiest_key_kept(): void
    {
        $this->authors();

        $html = $this->signedIn()->get('/moderation/authors?q=her&merge=beherith&merge=bherith&outcome=chained')->assertOk()->getContent();

        $this->assertStringContainsString('Merge 2 keys into one author', $html);
        $this->assertMatchesRegularExpression('/name="into" value="beherith"\s+checked/', $html);
        $this->assertStringContainsString('The key you kept is itself merged into another author.', $html);
        $this->assertStringContainsString('Merged in: <span class="font-mono">original from beherith</span>', $html);
        $this->assertStringContainsString('Every key containing &quot;her&quot;, by how many maps they made.', $html);
        $this->assertMatchesRegularExpression('/name="merge" value="bherith"\s+checked/', $html);
    }

    public function test_the_search_leaves_out_keys_it_does_not_match(): void
    {
        $this->authors();
        $this->credit('m5', 'Someone Else', 'someone else');

        $html = $this->signedIn()->get('/moderation/authors?q=her')->assertOk()->getContent();

        $this->assertStringContainsString('name="merge" value="beherith"', $html);
        $this->assertStringNotContainsString('name="merge" value="someone else"', $html);
    }

    public function test_a_merge_that_does_nothing_is_refused_and_keeps_the_ticked_keys_in_the_url(): void
    {
        $this->authors();

        $this->signedIn()->post('/moderation/authors/merge', [
            'into' => 'beherith', 'key' => ['beherith'], 'name' => '', 'typed_name' => '  ', 'note' => '', 'q' => 'her',
        ])->assertRedirect('/moderation/authors?outcome=refused&q=her&merge=beherith');

        $this->assertSame(['original from beherith'], DB::table('author_alias')->pluck('from_key')->all());
    }

    public function test_keeping_a_key_that_is_itself_merged_is_chained_and_changes_nothing(): void
    {
        $this->authors();

        $this->signedIn()->post('/moderation/authors/merge', ['into' => 'original from beherith', 'key' => ['original from beherith', 'bherith'], 'name' => 'Beherith'])
            ->assertRedirect('/moderation/authors?outcome=chained&merge=original+from+beherith&merge=bherith');

        $this->assertSame(['original from beherith'], DB::table('author_alias')->pluck('from_key')->all());
    }

    public function test_a_typed_name_wins_and_a_merge_that_worked_drops_the_ticks(): void
    {
        $this->authors();

        $this->signedIn()->post('/moderation/authors/merge', ['into' => 'beherith', 'key' => ['beherith', 'bherith'], 'name' => 'Beherith', 'typed_name' => 'Typed', 'note' => ' Typo ', 'q' => 'her'])
            ->assertRedirect('/moderation/authors?outcome=merged&q=her');

        $alias = DB::table('author_alias')->where('from_key', 'bherith')->first();
        $this->assertSame(['beherith', 'Typo'], [$alias->to_key, $alias->note]);
        $this->assertSame('Typed', DB::table('author_name')->where('key', 'beherith')->value('name'));
    }

    public function test_unmerging_deletes_the_alias(): void
    {
        $this->authors();
        DB::table('author_alias')->insert(['from_key' => 'bherith', 'to_key' => 'beherith', 'note' => null, 'set_at' => '2026-08-19 10:00:00.000000']);

        $this->signedIn()->post('/moderation/authors/unmerge', ['from' => 'bherith'])->assertRedirect('/moderation/authors');

        $this->assertSame(['original from beherith'], DB::table('author_alias')->pluck('from_key')->all());
    }

    private function gamesWorld(): void
    {
        $this->seedCatalogue();
        $byar = '00000000-0000-4000-8000-0000000000b1';
        DB::table('game')->insert([
            $this->gameRow($byar, 'BYAR', ['featured_at' => '2026-10-01 00:00:00.000000', 'featured_by' => self::MODERATOR]),
            $this->gameRow('00000000-0000-4000-8000-0000000000b2', 'XTA', ['hidden_at' => '2026-10-01 00:00:00.000000']),
        ]);
        DB::table('game_version')->where('game_id', self::GAME)->where('version', '1.0')->update(['version' => '1.9.0', 'hidden_at' => '2026-10-01 00:00:00.000000']);
        DB::table('game_download_offer')->insert(['id' => 5, 'game_id' => $byar, 'kind' => 'github', 'value' => 'beyond-all-reason/Beyond-All-Reason', 'asset' => 'bar.sdz',
            'offered_by' => self::STRANGER, 'state' => 'held', 'created_at' => '2026-10-01 00:00:00.000000']);
    }

    public function test_the_games_page_draws_offers_hidden_rows_and_features(): void
    {
        $this->gamesWorld();

        $html = $this->signedIn()->get('/moderation/games?visibility=game-shown')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Games - Moderation - Coilbox Hub</title>', $html);
        $this->assertStringContainsString('BYAR · GitHub repo', $html);
        $this->assertStringContainsString('beyond-all-reason/Beyond-All-Reason, picking bar.sdz', $html);
        $this->assertStringContainsString('>Game shown again.</p>', $html);
        $this->assertStringContainsString('BA 1.9.0', $html);
        $this->assertStringContainsString('>Unfeature</button>', $html);
    }

    public function test_a_flash_key_nobody_wrote_puts_no_words_on_the_page(): void
    {
        $this->gamesWorld();

        $this->signedIn()->get('/moderation/games?visibility=You+have+been+hacked')->assertOk()->assertDontSee('You have been hacked');
    }

    public function test_approving_a_request_moves_ownership_in_the_same_breath(): void
    {
        $this->seedCatalogue();
        DB::table('game_ownership_request')->insert(['id' => 3, 'game_id' => self::GAME, 'requested_by' => self::STRANGER, 'requested_by_name' => 'Stranger',
            'state' => 'open', 'created_at' => '2026-10-01 00:00:00.000000']);

        $this->signedIn()->post('/moderation/ownership/decide', ['kind' => 'game', 'request_id' => '3', 'approve' => 'true'])->assertRedirect('/moderation/ownership');

        $request = DB::table('game_ownership_request')->find(3);
        $this->assertSame(['approved', self::MODERATOR], [$request->state, $request->decided_by]);
        $this->assertSame(self::STRANGER, DB::table('game')->where('id', self::GAME)->value('owner_user_id'));
    }

    public function test_unhiding_from_the_queue_redirects_with_the_key_of_the_confirmation(): void
    {
        $this->gamesWorld();

        $this->signedIn()->post('/moderation/games/visibility', ['shortname' => 'XTA', 'hidden' => 'false', 'onSuccess' => 'moderation'])
            ->assertRedirect('/moderation/games?visibility=game-shown');

        $game = DB::table('game')->where('shortname', 'XTA')->first();
        $this->assertSame([null, null], [$game->hidden_at, $game->hidden_by]);
    }

    public function test_featuring_a_game_records_who_did_it(): void
    {
        $this->seedCatalogue();

        $this->signedIn()->from('/moderation/games')->post('/moderation/games/feature', ['shortname' => 'BA', 'featured' => 'true'])
            ->assertSessionHas('toggle.message', GameDecisions::FEATURED_MESSAGES['featured']);

        $game = DB::table('game')->where('shortname', 'BA')->first();
        $this->assertSame(self::MODERATOR, $game->featured_by);
        $this->assertNotNull($game->featured_at);
    }

    public function test_featuring_a_game_nobody_has_is_not_found(): void
    {
        $this->signedIn()->from('/moderation/games')->post('/moderation/games/feature', ['shortname' => 'NOPE', 'featured' => 'true'])
            ->assertSessionHas('toggle.message', GameDecisions::FEATURED_MESSAGES['notFound']);
    }

    public function test_an_offer_decided_already_says_so_and_a_refusal_says_whose_it_is(): void
    {
        $this->gamesWorld();
        DB::table('game_download_offer')->insert(['id' => 6, 'game_id' => self::GAME, 'kind' => 'github', 'value' => 'a/b', 'offered_by' => self::STRANGER,
            'state' => 'declined', 'created_at' => '2026-10-01 00:00:00.000000']);

        $this->signedIn()->from('/moderation/games')->post('/moderation/games/offer', ['offer' => '6', 'accept' => 'true'])
            ->assertSessionHas('toggle.message', GameDecisions::OFFER_MESSAGES['gone']);

        $this->signedIn()->from('/moderation/games')->post('/moderation/games/offer', ['offer' => 'x'])
            ->assertSessionHas('toggle.message', GameDecisions::OFFER_MESSAGES['notSent']);

        DB::table('user_capability')->delete();
        $this->signedIn()->from('/moderation/games')->post('/moderation/games/offer', ['offer' => '5', 'accept' => 'true'])
            ->assertSessionHas('toggle.message', GameDecisions::OFFER_MESSAGES['notAllowed']);
        $this->assertSame('held', DB::table('game_download_offer')->find(5)->state);
    }

    public function test_a_moderator_accepting_an_offer_adds_the_download_to_the_game(): void
    {
        $this->gamesWorld();

        $this->signedIn()->from('/moderation/games')->post('/moderation/games/offer', ['offer' => '5', 'accept' => 'true'])
            ->assertSessionHas('toggle.message', GameDecisions::OFFER_MESSAGES['accepted']);

        $this->assertSame('accepted', DB::table('game_download_offer')->find(5)->state);
        $this->assertSame(1, DB::table('game_download_source')->where('game_id', '00000000-0000-4000-8000-0000000000b1')->where('value', 'beyond-all-reason/Beyond-All-Reason')->count());
    }
}
