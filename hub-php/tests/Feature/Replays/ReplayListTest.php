<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\ReplayAnalyses;
use App\Domain\Replays\TrackChecks;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The replays page (#666) over two real replays put through the real check: a
 * Beyond All Reason three against three on Tangerine, played 26 November 2026
 * for 15:35, and a SplinterFaction player against an AI on Tumult, played in
 * October for 8:21.
 */
class ReplayListTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;
    use SeedsGameCatalogue;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'],
            'hub.mirrors.next_secret_key' => '',
            'app.url' => 'https://hub.test',
        ]);
        $this->replayMirror();
        // Every table the pages read is local here, so a request out would be a mistake.
        Http::preventStrayRequests();
        Queue::fake();
    }

    private function listBar(): void
    {
        $this->uploaded(self::BAR, 'bar-tangerine', self::summary('bar-tangerine'), 'Charlson');
        $this->check(self::BAR);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::BAR)->value('state'));
    }

    private function listSf(): void
    {
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::SF)->value('state'));
    }

    private function listBoth(): void
    {
        $this->listBar();
        $this->listSf();
    }

    /** @return list<string> the game ids the page lists, in order */
    private function listed(string $query = ''): array
    {
        $html = $this->get('/replays'.$query)->assertOk()->getContent();
        preg_match_all('#<h2[^>]*><a [^>]*href="/replays/([0-9a-f]{32})"#', $html, $found);

        return $found[1];
    }

    /** The map catalogue holds Tangerine, with a minimap, and a licence that lets it be shown. */
    private function catalogueTangerine(string $licence = 'allowed'): void
    {
        $now = '2026-10-01 10:00:00.000000';
        $id = 'aaaaaaaa-0000-4000-8000-000000000001';
        DB::table('map')->insert([
            'id' => $id, 'map_name' => 'Tangerine_Remake 1.0', 'slug' => 'tangerine-remake', 'display_name' => 'Tangerine',
            'width_elmos' => 8192, 'height_elmos' => 8192, 'world_height_min' => 0.0, 'world_height_max' => 100.0,
            'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h', 'source_archive' => 'tangerine',
            'catalog_version' => 1, 'facts_digest' => 'd', 'seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('asset_licence')->insert([
            'id' => 'bbbbbbbb-0000-4000-8000-000000000001', 'all_maps' => true, 'checked_at' => $now, 'checked_by' => 'test',
            'redistribute_extracted' => $licence, 'redistribute_rendered' => $licence, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('asset')->insert([
            'id' => 'cccccccc-0000-4000-8000-000000000001', 'map_name' => 'Tangerine_Remake 1.0', 'variant' => 'minimap',
            'source_hash' => 'raw', 'hash' => str_repeat('a', 64), 'encode_profile' => 'webp', 'path' => 'maps/tangerine.webp',
            'origin' => 'extracted', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 128, 'height' => 128,
            'source_archive' => 'tangerine', 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function analyse(string $gameId): void
    {
        $events = file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.events.jsonl'));
        $id = DB::table('replay_analysis_submission')->insertGetId([
            'game_id' => $gameId, 'user_id' => self::USER, 'logger_version' => 6, 'sha256' => hash('sha256', $events),
            'size' => strlen($events), 'events' => $events, 'state' => 'checking', 'sent_at' => '2026-11-26 10:00:00.000000',
        ]);
        $this->assertSame('kept', ReplayAnalyses::check($id));
    }

    public function test_the_page_with_no_replays_says_so_and_is_in_the_navigation(): void
    {
        $this->get('/replays')->assertOk()
            ->assertSee('Nobody has shared a replay yet.')
            ->assertSee('href="/replays/data"', false)
            ->assertDontSee('Clear the filters')
            ->assertSeeInOrder(['href="/games"', 'href="/replays"', 'aria-current="page"'], false);
        $this->get('/replays?player=nobody')->assertOk()->assertSee('No replay matches that.')->assertSee('Clear the filters');
    }

    public function test_one_replay_shows_its_map_game_sides_winner_length_and_date(): void
    {
        $this->catalogueTangerine();
        $this->listBar();

        $this->get('/replays')->assertOk()
            ->assertSee('Tangerine')
            ->assertSee('maps/tangerine.webp')
            ->assertSee('alt="Minimap of Tangerine_Remake 1.0"', false)
            ->assertSee('Beyond All Reason test-32071-e1cbffe')
            ->assertSeeInOrder(['Team 1', 'Charlson', 'legcom', '[Error]NoHorny', 'Cortex', '[Error]MarketMaker', 'Team 2', 'Harith23', 'Armada', 'Manathan', 'ex0rc1st'])
            ->assertSee('15:35')
            ->assertSee('3 v 3')
            ->assertSee('datetime="2026-11-26T20:10:37Z"', false)
            ->assertSee('href="/replays?player=Charlson"', false)
            ->assertSee('href="/replays?player=%5BError%5DNoHorny"', false)
            ->assertDontSee('Slimelamp')
            ->assertDontSee('SKALLBAG')
            ->assertDontSee('No winner')
            ->assertDontSee('>Analysis</li>', false)
            ->assertDontSee('bot</span>', false)
            ->assertDontSee('bots</span>', false)
            ->assertSee('Page 1 of 1, 1 replay');
        $this->assertSame(1, substr_count($this->get('/replays')->getContent(), 'Team 1 won'));
    }

    public function test_the_result_is_hidden_until_the_visitor_asks_for_it(): void
    {
        $this->listBar();
        $html = $this->get('/replays')->assertOk()->getContent();

        // The checkbox is not a filter, so it has no name and is never sent.
        // It has the same label as the box on a replay's page, as it is the same choice.
        $this->assertMatchesRegularExpression('#<input type="checkbox" id="replays-show-results" class="[^"]*">\s*Show who won#', $html);
        // Every mark of the result is one the page's style hides until the checkbox is ticked.
        $this->assertMatchesRegularExpression('#<p data-result[^>]*>Team 1 won</p>#', $html);
        $this->assertSame(2, substr_count($html, 'data-winner'));
        $this->assertStringNotContainsString('Winner', $html);
        $css = (string) file_get_contents(resource_path('css/app.css'));
        $this->assertStringContainsString("[data-result] {\n    display: none;\n}", $css);
        $this->assertStringContainsString("body:has(#replays-show-results:checked) [data-result] {\n    display: block;\n}", $css);
    }

    public function test_a_start_unit_with_no_faction_is_shown_by_the_catalogues_name_for_it(): void
    {
        $this->listBar();
        $this->get('/replays')->assertSee('>legcom</span>', false);

        $this->seedCatalogue();
        DB::table('game')->where('id', self::GAME)->update(['display_name' => 'Beyond All Reason']);
        DB::table('game_unit')->where('unit_name', 'armcom')->update(['unit_name' => 'legcom', 'full_name' => 'Legion Commander']);

        $this->get('/replays')->assertSee('>Legion Commander</span>', false)->assertDontSee('>legcom</span>', false);
    }

    /** Beyond All Reason's catalogue, with logos for Armada and Legion and none for Cortex (#779). */
    private function catalogueBar(): void
    {
        $now = '2026-10-01 10:00:00.000000';
        $id = 'aaaaaaaa-0000-4000-8000-0000000000b1';
        DB::table('game')->insert([
            'id' => $id, 'shortname' => 'BYAR', 'display_name' => 'Beyond All Reason', 'links' => '[]', 'start_units' => '["armcom","corcom","legcom"]',
            'conquest_factions' => '[]', 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (['armada' => 'Armada', 'cortex' => 'Cortex', 'legion' => 'Legion'] as $key => $name) {
            DB::table('game_faction')->insert(['game_id' => $id, 'key' => $key, 'name' => $name]);
        }
        foreach (['armcom' => 'armada', 'corcom' => 'cortex'] as $unit => $faction) {
            DB::table('game_unit')->insert([
                'game_id' => $id, 'unit_name' => $unit, 'faction_key' => $faction, 'build_options' => '[]', 'stats' => '{}',
                'facts_digest' => '', 'morph_targets' => '[]', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach (['armada', 'legion'] as $n => $key) {
            DB::table('asset')->insert([
                'id' => 'cccccccc-0000-4000-8000-00000000010'.$n, 'game' => 'BYAR', 'faction_key' => $key, 'variant' => 'logo',
                'source_hash' => 'raw', 'hash' => str_repeat('b', 64), 'encode_profile' => 'webp', 'path' => 'factions/byar/'.$key.'.webp',
                'origin' => 'extracted', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 64, 'height' => 64,
                'source_archive' => 'byar', 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function test_a_known_faction_shows_its_logo_with_its_name_as_alt_and_an_unlogoed_one_shows_text(): void
    {
        $this->listBar();
        $this->catalogueBar();

        $html = $this->get('/replays')->assertOk()
            ->assertSee('alt="Armada"', false)
            ->assertSee('factions/byar/armada.webp')
            ->assertSee('>Cortex</span>', false)
            ->getContent();
        // legcom is in no catalogue unit. It is placed in Legion as the one start unit missing from the catalogue while Legion is the one faction with no start unit.
        $this->assertStringContainsString('alt="Legion"', $html);
        $this->assertStringContainsString('factions/byar/legion.webp', $html);
        $this->assertStringNotContainsString('alt="Cortex"', $html);
    }

    public function test_a_replay_page_shows_the_logos_in_its_players_table(): void
    {
        $this->listBar();
        $this->catalogueBar();

        $html = $this->get('/replays/'.self::BAR)->assertOk()->getContent();
        // The table prints the faction's name beside an empty-alt logo, so a screen reader hears it once.
        $this->assertMatchesRegularExpression('#<img src="[^"]*legion\.webp" alt="" #', $html);
        $this->assertMatchesRegularExpression('#<img src="[^"]*armada\.webp" alt="" #', $html);
        $this->assertStringNotContainsString('cortex.webp', $html);
        $this->assertStringContainsString('>Legion</span>', $html);
        $this->assertStringNotContainsString('>legcom</span>', $html);
        $this->assertStringContainsString('>Cortex</span>', $html);
    }

    public function test_a_failed_logo_read_shows_names_and_no_error(): void
    {
        $this->listBar();
        $this->catalogueBar();
        DB::beforeExecuting(function (string $sql, array $bindings, Connection $connection) {
            if (str_contains($sql, 'faction_key') && str_contains($sql, 'asset')) {
                throw new QueryException((string) $connection->getName(), $sql, $bindings, new \PDOException('gone'));
            }
        });

        $html = $this->get('/replays')->assertOk()->getContent();
        $this->assertStringNotContainsString('factions/byar', $html);
        $this->assertStringContainsString('>Cortex</span>', $html);
    }

    public function test_players_with_no_known_faction_show_text_only(): void
    {
        $this->listBar();

        $html = $this->get('/replays')->assertOk()->assertSee('>legcom</span>', false)->getContent();
        $this->assertStringNotContainsString('factions/', $html);
    }

    public function test_logos_are_read_in_one_asset_query_per_page(): void
    {
        $this->listBar();
        $this->catalogueBar();

        foreach (['/replays', '/replays/'.self::BAR] as $url) {
            Cache::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            $reads = array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'faction_key') && str_contains($q['query'], 'asset'));
            DB::disableQueryLog();
            $this->assertCount(1, $reads, $url);
        }
    }

    public function test_a_player_with_no_faction_shows_a_name_alone_and_an_ai_is_marked_and_not_linked(): void
    {
        $this->listSf();
        DB::table('replay_player')->where('game_id', self::SF)->update(['faction' => null]);

        $html = $this->get('/replays')->assertOk()
            ->assertSeeInOrder(['Team 1', 'Player', 'Team 2', 'Enemy (AI)'])
            ->assertSee('1 v 1')
            ->assertSee('1 bot')
            ->assertDontSee('player=Enemy', false)
            ->getContent();
        $this->assertMatchesRegularExpression('#>Player</span>\s*</li>#', $html);
    }

    public function test_the_format_filter_counts_ais_as_seats(): void
    {
        $this->listBoth();

        $this->assertSame([self::SF], $this->listed('?format=1v1'));
        $this->assertSame([self::BAR], $this->listed('?format=teams'));
        $this->assertSame([], $this->listed('?format=ffa'));
        $this->get('/replays?format=teams')->assertSee('<a aria-current="true" class="', false);
        $this->assertMatchesRegularExpression('#<a aria-current="true" class="[^"]*" href="/replays\?format=teams">Teams</a>#', $this->get('/replays?format=teams')->getContent());

        // Every one of the six players on a team of their own is a free for all.
        foreach (DB::table('replay_player')->where('game_id', self::BAR)->where('kind', 'player')->pluck('number') as $ally => $number) {
            DB::table('replay_player')->where('game_id', self::BAR)->where('number', $number)->update(['ally_team' => $ally]);
        }
        $this->assertSame([self::BAR], $this->listed('?format=ffa'));
        $this->assertSame([], $this->listed('?format=teams'));
        $this->get('/replays')->assertSee('6 way FFA');

        $this->assertSame([self::BAR, self::SF], $this->listed('?format=2v2'));
    }

    public function test_the_bots_filter(): void
    {
        $this->listBoth();

        $this->assertSame([self::BAR], $this->listed('?bots=no'));
        $this->assertSame([self::SF], $this->listed('?bots=yes'));
        $this->get('/replays?bots=no')->assertSee('name="bots" value="no" checked', false)->assertSee('Clear');
        $this->get('/replays')->assertSee('name="bots" value="no" data-submit-on-change>', false);
    }

    public function test_the_quick_length_and_format_links_keep_the_other_filters_and_mark_the_current_one(): void
    {
        $this->listBoth();

        $this->get('/replays?game=SplinterFaction&min_length=15&max_length=30')->assertOk()
            ->assertSee('<a aria-current="true" class="', false)
            ->assertSee('href="/replays?game=SplinterFaction&amp;max_length=15"', false)
            ->assertSee('href="/replays?game=SplinterFaction&amp;min_length=30"', false)
            ->assertSee('href="/replays?game=SplinterFaction&amp;min_length=15&amp;max_length=30&amp;format=1v1"', false)
            ->assertSeeInOrder(['Medium', '15 to 30 min'])
            // A length a quick link chose leaves "More filters" closed.
            ->assertDontSee('<details open', false);
        // Medium, and Any format.
        $this->assertSame(2, substr_count($this->get('/replays?min_length=15&max_length=30')->getContent(), 'aria-current="true"'));

        // A length no quick link gives selects none of them, so only Any format is marked, and opens "More filters".
        $this->get('/replays?min_length=5')->assertSee('<details open', false);
        $this->assertSame(1, substr_count($this->get('/replays?min_length=5')->getContent(), 'aria-current="true"'));
    }

    public function test_a_map_the_catalogue_does_not_publish_gets_a_drawing(): void
    {
        $this->catalogueTangerine('refused');
        $this->listBar();

        $this->get('/replays')->assertOk()
            ->assertSee('Tangerine_Remake 1.0')
            ->assertDontSee('maps/tangerine.webp')
            ->assertSee('<svg viewBox', false);
    }

    public function test_only_listed_replays_appear(): void
    {
        $this->listBoth();
        foreach (['uploading', 'checking', 'removed'] as $state) {
            DB::table('replay')->where('game_id', self::BAR)->update(['state' => $state]);

            $this->assertSame([self::SF], $this->listed(), $state);
            $this->get('/replays')->assertDontSee('Charlson')->assertDontSee('Tangerine_Remake');
        }
    }

    public function test_the_newest_match_comes_first(): void
    {
        $this->listSf();
        $this->listBar();

        $this->assertSame([self::BAR, self::SF], $this->listed());
    }

    public function test_the_game_filter(): void
    {
        $this->listBoth();

        $this->assertSame([self::SF], $this->listed('?game=SplinterFaction'));
        $this->assertSame([self::BAR], $this->listed('?game=Beyond+All+Reason'));
        $this->assertSame([], $this->listed('?game=Beyond'));
        $this->get('/replays?game=SplinterFaction')->assertSee('<option value="SplinterFaction" selected>', false)->assertSee('Beyond All Reason</option>', false);
    }

    public function test_the_map_filter_keeps_a_map_with_no_replay_chosen(): void
    {
        $this->listBoth();

        $this->assertSame([self::BAR], $this->listed('?map=Tangerine_Remake+1.0'));
        $this->assertSame([], $this->listed('?map=Comet+1.8'));
        $this->get('/replays?map=Comet+1.8')->assertSee('<option value="Comet 1.8" selected>', false);
    }

    public function test_the_player_filter_matches_a_whole_player_name_in_any_case(): void
    {
        $this->listBoth();

        $this->assertSame([self::BAR], $this->listed('?player=charlson'));
        $this->assertSame([self::BAR], $this->listed('?player=%5BERROR%5Dnohorny'));
        $this->assertSame([self::SF], $this->listed('?player=Player'));
        $this->assertSame([], $this->listed('?player=Charl'));
        // A spectator and an AI are not players.
        $this->assertSame([], $this->listed('?player=Slimelamp'));
        $this->assertSame([], $this->listed('?player=Enemy'));
    }

    public function test_the_player_count_filter(): void
    {
        $this->listBoth();

        $this->assertSame([self::BAR], $this->listed('?min_players=2'));
        $this->assertSame([self::SF], $this->listed('?max_players=5'));
        $this->assertSame([self::BAR], $this->listed('?min_players=6&max_players=6'));
        $this->assertSame([], $this->listed('?min_players=7'));
    }

    public function test_the_length_filter_is_in_minutes(): void
    {
        $this->listBoth();

        $this->assertSame([self::BAR], $this->listed('?min_length=9'));
        $this->assertSame([self::SF], $this->listed('?max_length=15'));
        $this->assertSame([self::BAR, self::SF], $this->listed('?min_length=8&max_length=16'));
        $this->assertSame([], $this->listed('?min_length=16'));
    }

    public function test_the_date_filter_includes_both_days(): void
    {
        $this->listBoth();

        $this->assertSame([self::BAR], $this->listed('?from=2026-11-26'));
        $this->assertSame([self::SF], $this->listed('?to=2026-11-25'));
        $this->assertSame([self::BAR], $this->listed('?from=2026-11-26&to=2026-11-26'));
        $this->assertSame([], $this->listed('?from=2026-11-27'));
    }

    public function test_the_analysis_filter_and_mark(): void
    {
        $this->listBoth();
        $this->analyse(self::SF);

        $this->assertSame([self::SF], $this->listed('?analysis=yes'));
        $this->assertSame([self::BAR], $this->listed('?analysis=no'));
        $this->assertSame(1, substr_count($this->get('/replays')->getContent(), '>Analysis</li>'));
        $this->get('/replays?analysis=no')->assertDontSee('>Analysis</li>', false);
    }

    public function test_the_track_filter_and_mark_count_only_a_listed_track(): void
    {
        $this->listBoth();
        $bytes = file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.cbtrack'));
        DB::table('replay_track')->insert([
            'game_id' => self::SF, 'format_version' => 1, 'state' => 'checking', 'uploader' => self::USER, 'sha256' => hash('sha256', $bytes),
            'size' => strlen($bytes), 'upload_mirror_id' => 'jj-darkstars', 'upload_id' => '44444444-4444-4444-8444-444444444444',
            'created_at' => '2026-11-26 11:00:00.000000', 'updated_at' => '2026-11-26 11:00:00.000000',
        ]);
        $this->assertSame([], $this->listed('?track=yes'));
        $this->get('/replays')->assertDontSee('>Track</li>', false);

        Http::fake(['https://mirror.test/tracks/'.self::SF.'.cbtrack' => Http::response($bytes)]);
        $this->assertSame('listed', TrackChecks::check(self::SF, 1));

        $this->assertSame([self::SF], $this->listed('?track=yes'));
        $this->assertSame([self::BAR], $this->listed('?track=no'));
        $this->assertSame(1, substr_count($this->get('/replays')->getContent(), '>Track</li>'));
        $this->get('/replays?track=no')->assertDontSee('>Track</li>', false)->assertSee('<option value="no" selected>Without a track</option>', false);
        $this->get('/replays?track=maybe')->assertDontSee('Clear');
    }

    public function test_the_stats_filter_and_mark_count_only_a_kept_stats_file(): void
    {
        $this->listBoth();
        $stats = fn (string $gameId, string $state) => DB::table('replay_stats_submission')->insertGetId([
            'game_id' => $gameId, 'user_id' => self::USER, 'stats_version' => 1, 'sha256' => hash('sha256', $gameId),
            'size' => 10, 'state' => $state, 'sent_at' => '2026-11-26 11:00:00.000000',
        ]);
        $stats(self::BAR, 'checking');
        $this->assertSame([], $this->listed('?stats=yes'));
        $this->get('/replays')->assertDontSee('>Stats</li>', false);

        DB::table('replay_stats')->insert([
            'game_id' => self::SF, 'stats_version' => 1, 'submission_id' => $stats(self::SF, 'kept'), 'sha256' => hash('sha256', 'stats'),
            'size' => 10, 'file' => 'x', 'kept_at' => '2026-11-26 11:00:00.000000',
        ]);

        $this->assertSame([self::SF], $this->listed('?stats=yes'));
        $this->assertSame([self::BAR], $this->listed('?stats=no'));
        $this->assertSame(1, substr_count($this->get('/replays')->getContent(), '>Stats</li>'));
        $this->get('/replays?stats=no')->assertDontSee('>Stats</li>', false)->assertSee('<option value="no" selected>Without match stats</option>', false);
        $this->get('/replays?stats=maybe')->assertDontSee('Clear');
    }

    public function test_a_value_that_makes_no_sense_is_not_applied(): void
    {
        $this->listBoth();

        $this->assertSame([self::BAR, self::SF], $this->listed('?min_players=lots&max_length=-1&from=2026-13-01&to=yesterday&analysis=maybe&page=zero&nonsense=1&player=+'));
        $this->get('/replays?analysis=maybe')->assertDontSee('Clear');
    }

    public function test_paging_keeps_the_filters(): void
    {
        $this->listBar();
        $replay = (array) DB::table('replay')->where('game_id', self::BAR)->first();
        // Copies of the checked replay, each a minute older than the one before.
        for ($i = 1; $i <= 24; $i++) {
            DB::table('replay')->insert(['game_id' => sprintf('%032x', $i), 'started_at' => gmdate('Y-m-d H:i:s', strtotime('2026-11-26 00:00:00 UTC') - 60 * $i)] + $replay);
        }

        $first = $this->listed('?min_players=2');
        $this->assertCount(24, $first);
        $this->assertSame([self::BAR, sprintf('%032x', 1)], array_slice($first, 0, 2));
        $this->get('/replays?min_players=2')->assertSee('Page 1 of 2, 25 replays')->assertSee('href="/replays?min_players=2&amp;page=2"', false);

        $this->assertSame([sprintf('%032x', 24)], $this->listed('?min_players=2&page=2'));
        $this->get('/replays?min_players=2&page=2')->assertSee('Page 2 of 2')->assertSee('href="/replays?min_players=2"', false);

        $this->get('/replays?min_players=2&page=3')->assertOk()->assertSee('That page is past the last replay.');
    }

    public function test_a_game_page_links_to_its_replays_when_it_has_some(): void
    {
        $this->seedCatalogue();
        $this->get('/games/BA')->assertOk()->assertDontSee('/replays?game=', false);

        $this->listBar();
        DB::table('replay')->where('game_id', self::BAR)->update(['game' => 'Balanced Annihilation']);

        $this->get('/games/BA')->assertOk()
            ->assertSee('href="/replays?game=Balanced+Annihilation"', false)
            ->assertSee('1 shared match');
    }

    public function test_a_map_page_links_to_its_replays_when_it_has_some(): void
    {
        $this->catalogueTangerine();
        $this->get('/map/tangerine-remake')->assertOk()->assertDontSee('/replays?map=', false);

        $this->listBar();

        $this->get('/map/tangerine-remake')->assertOk()
            ->assertSee('href="/replays?map=Tangerine_Remake+1.0"', false)
            ->assertSee('See the 1 shared match on this map');
    }
}
