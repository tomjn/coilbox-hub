<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MatchStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The replay page's Units tab (#911), for the real SplinterFaction replay on
 * Tumult: team 0 against team 1. The stats file is written by hand from
 * Coilbox's `docs/reference/match-stats-format.md`, version 7.
 */
class ReplayUnitStatsTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;
    use SeedsGameCatalogue;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->replayMirror();
        Queue::fake();
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
    }

    /**
     * Team 0's tanks killed two of team 1's tanks and its tower, and its tower
     * killed a third tank. Team 1's tanks killed two of team 0's. Team 0 built
     * two scouts and three walls that did nothing, and walls have no cost.
     *
     * @return array<string, mixed>
     */
    private static function statsFile(int $version = 7, bool $damage = true, int $logger = 10): array
    {
        $file = [
            'statsVersion' => $version, 'gameId' => self::SF, 'loggerVersion' => $logger, 'recorderVersion' => 8, 'framesPerSecond' => 30,
            'firstFrame' => 0, 'lastFrame' => 9000, 'missing' => $damage ? [] : ['matchups.damage'],
            'unitTypes' => ['name' => ['tank', 'tower', 'scout', 'wall'], 'class' => ['offence', 'defence', 'intelligence', 'defence'],
                'metal' => [100, 200, 30, null], 'energy' => [null, null, null, null], 'icon' => [null, null, null, null], 'mobile' => [true, false, true, false]],
            'kills' => [
                'frame' => [100, 200, 300, 400, 500, 600], 'unit' => [10, 11, 30, 31, 32, 33], 'type' => [0, 0, 0, 0, 0, 1], 'team' => [0, 0, 1, 1, 1, 1],
                'killer' => [20, 21, 1, 2, 5, 1], 'killerType' => [0, 0, 0, 0, 1, 0], 'killerTeam' => [1, 1, 0, 0, 0, 0],
                'metal' => [100, 100, 100, 100, 100, 200], 'energy' => [0, 0, 0, 0, 0, 0],
            ],
            'teamUnitTypes' => [
                'team' => [0, 0, 0, 0, 1, 1], 'type' => [0, 1, 2, 3, 0, 1],
                'built' => [5, 1, 2, 3, 4, 1], 'lost' => [2, 0, 0, 0, 3, 1], 'kills' => [3, 1, 0, 0, 2, 0],
                'killedMetal' => [400, 100, 0, 0, 200, 0], 'killedEnergy' => [0, 0, 0, 0, 0, 0],
                'damageDealt' => [3000, 800, 0, 0, 1500, 0], 'damageTaken' => [1500, 0, 0, 0, 2800, 1000],
            ],
        ];
        if ($version >= 7) {
            $file['matchups'] = [
                'team' => [0, 0, 0, 1], 'type' => [0, 0, 1, 0], 'targetTeam' => [1, 1, 1, 0], 'targetType' => [0, 1, 0, 0],
                'damage' => [2000, 1000, 800, 1500], 'kills' => [2, 1, 1, 2], 'killedMetal' => [200, 200, 100, 200], 'killedEnergy' => [0, 0, 0, 0],
            ];
            if (! $damage) {
                unset($file['matchups']['damage']);
            }
        }

        return $file;
    }

    /** @param array<string, mixed> $file */
    private function keep(array $file): void
    {
        $bytes = gzencode(json_encode($file));
        $sha = hash('sha256', $bytes);
        $id = DB::table('replay_stats_submission')->insertGetId([
            'game_id' => self::SF, 'user_id' => self::USER, 'stats_version' => $file['statsVersion'], 'sha256' => $sha, 'size' => strlen($bytes),
            'state' => 'kept', 'sent_at' => '2026-12-06 10:00:00.000000', 'checked_at' => '2026-12-06 10:00:00.000000',
        ]);
        DB::table('replay_stats')->insert([
            'game_id' => self::SF, 'stats_version' => $file['statsVersion'], 'submission_id' => $id, 'sha256' => $sha,
            'size' => strlen($bytes), 'file' => $bytes, 'kept_at' => '2026-12-06 10:00:00.000000',
        ]);
    }

    /** Each row of the unit table as text, by unit name. @return array<string, string> */
    private static function rows(string $page): array
    {
        preg_match_all('#<tr data-unit-row="([^"]+)".*?</tr>#s', $page, $m, PREG_SET_ORDER);
        $rows = [];
        foreach ($m as [$row, $name]) {
            $rows[$name] = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($row))));
        }

        return $rows;
    }

    /** The text of one list under the chosen row. */
    private static function matchups(string $page, string $side): string
    {
        preg_match('#<div data-matchups="'.$side.'".*?</div>#s', $page, $m);

        return trim(preg_replace('/\s+/', ' ', strip_tags($m[0] ?? '')));
    }

    private function units(string $query = ''): string
    {
        return $this->get('/replays/'.self::SF.'?tab=units'.$query)->assertOk()->getContent();
    }

    public function test_the_table_has_a_row_for_each_unit_type_of_the_first_team_most_value_killed_first(): void
    {
        $this->keep(self::statsFile());

        $rows = self::rows($this->units());
        // Name, built, lost, kills, value killed, value lost, damage dealt, damage taken, killed for each metal, then the link.
        $this->assertSame([
            'tank' => 'tank 5 2 3 400 200 3,000 1,500 0.80 Kills of tank',
            'tower' => 'tower 1 0 1 100 0 800 0 0.50 Kills of tower',
            'scout' => 'scout 2 0 0 0 0 0 0 0.00 Kills of scout',
            'wall' => 'wall 3 0 0 0 0 0 0 – Kills of wall',
        ], $rows);
    }

    public function test_a_unit_type_that_was_built_and_did_nothing_shows_zeros(): void
    {
        $this->keep(self::statsFile());

        $this->assertSame('scout 2 0 0 0 0 0 0 0.00 Kills of scout', self::rows($this->units())['scout']);
    }

    public function test_a_rows_kills_equal_the_sum_of_its_matchup_rows(): void
    {
        $this->keep(self::statsFile());

        $page = $this->units('&team=0&unit=tank');
        $this->assertStringStartsWith('tank 5 2 3 400', self::rows($page)['tank']);
        // Unit, kills, value killed, damage.
        $this->assertSame('What it killed Picture Unit Kills Value killed Damage tank 2 200 2,000 tower 1 200 1,000', self::matchups($page, 'killed'));
        preg_match_all('#<div data-matchups="killed".*?</div>#s', $page, $m);
        preg_match_all('#<td class="py-1 pr-3 text-right tabular-nums">(\d+)</td>\s*<td#', $m[0][0], $kills);
        $this->assertSame(3, array_sum(array_map('intval', $kills[1])));
        $this->assertSame('What killed it Picture Unit Kills Value killed Damage tank 2 200 1,500', self::matchups($page, 'killedBy'));
    }

    public function test_a_unit_that_killed_nothing_and_was_not_killed_says_so(): void
    {
        $this->keep(self::statsFile());

        $page = $this->units('&unit=scout');
        $this->assertSame('What it killed Nothing.', self::matchups($page, 'killed'));
        $this->assertSame('What killed it Nothing.', self::matchups($page, 'killedBy'));
    }

    public function test_the_sort_and_team_come_from_the_address_and_links_keep_them(): void
    {
        $this->keep(self::statsFile());

        $this->assertSame(['scout', 'tank', 'tower', 'wall'], array_keys(self::rows($this->units('&sort=name'))));
        $this->assertSame(['tank', 'wall', 'scout', 'tower'], array_keys(self::rows($this->units('&sort=built'))));
        // Nothing to sort by sorts last.
        $this->assertSame(['tank', 'tower', 'scout', 'wall'], array_keys(self::rows($this->units('&sort=return'))));
        $this->assertSame(['tank', 'tower'], array_keys(self::rows($this->units('&sort=nonsense&team=1'))));

        $page = $this->units('&team=1&sort=lost');
        $this->assertStringContainsString('href="/replays/'.self::SF.'?tab=units&amp;team=1&amp;sort=lost&amp;unit=tank#replay-units"', $page);
        $this->assertStringContainsString('href="/replays/'.self::SF.'?tab=units&amp;team=0&amp;sort=lost#replay-units"', $page);
        $this->assertStringContainsString('aria-sort="descending"', $page);
        // A team with no rows falls back to the first.
        $this->assertSame(['tank', 'tower', 'scout', 'wall'], array_keys(self::rows($this->units('&team=9'))));
    }

    public function test_a_team_the_page_does_not_know_is_numbered_from_1(): void
    {
        $file = self::statsFile();
        foreach ($file['teamUnitTypes'] as $column => $values) {
            $file['teamUnitTypes'][$column][] = $column === 'team' ? 7 : $values[0];
        }
        $this->keep($file);

        $page = $this->units();
        $this->assertStringContainsString('Team 8', $page);
        $this->assertStringNotContainsString('Team 7', $page);
    }

    public function test_the_figures_hide_with_the_result(): void
    {
        $this->keep(self::statsFile());

        $page = $this->units();
        $this->assertStringContainsString('Whole match figures are hidden with the result.', $page);
        $this->assertStringContainsString('<nav aria-label="Team" class="hidden [body:has(#replays-show-results:checked)_&]:block">', $page);
        $this->assertStringContainsString('<div id="replay-units" class="hidden scroll-mt-4 flex-col gap-3 [body:has(#replays-show-results:checked)_&]:flex">', $page);
    }

    public function test_the_team_choice_stays_beside_the_map_and_the_table_runs_the_page_width_below_it(): void
    {
        $this->keep(self::statsFile());

        $page = $this->units();
        // The team choice closes the Match section, then the grid holding the map ends, then the table starts (#943).
        $this->assertMatchesRegularExpression('~aria-label="Match".*?<nav aria-label="Team".*?</nav>\s*</section>\s*</section>\s*</div>\s*<div id="replay-units"~s', $page);
        $this->assertSame(1, substr_count($page, 'data-unit-stats'));
        $this->assertSame(1, substr_count($page, 'id="replay-units"'));
    }

    public function test_the_tabs_wrap_instead_of_scrolling_sideways(): void
    {
        $this->keep(self::statsFile());

        $page = $this->units();
        $this->assertMatchesRegularExpression('~<nav aria-label="Replay sections" class="w-fit max-w-full rounded-lg bg-neutral-900 p-1">\s*<ul class="flex flex-wrap gap-1 text-sm">~', $page);
        foreach (['Summary', 'Economy', 'Build orders', 'Armies', 'Battles', 'Units', 'Events and chat'] as $label) {
            $this->assertMatchesRegularExpression('~aria-label="Replay sections".*?>'.$label.'</a>~s', $page);
        }
    }

    public function test_without_matchup_damage_the_lists_have_no_damage_column(): void
    {
        $this->keep(self::statsFile(damage: false));

        $page = $this->units('&unit=tank');
        $this->assertSame('What it killed Picture Unit Kills Value killed tank 2 200 tower 1 200', self::matchups($page, 'killed'));
    }

    public function test_a_log_before_unit_damage_leaves_the_damage_columns_out(): void
    {
        $this->keep(self::statsFile(logger: 4));

        $page = $this->units();
        $this->assertSame('tank 5 2 3 400 200 0.80 Kills of tank', self::rows($page)['tank']);
        $this->assertStringNotContainsString('Damage dealt', $page);
        $this->assertStringContainsString('Damage was not recorded in this match.', $page);
    }

    public function test_a_file_before_matchups_shows_the_table_with_no_way_to_choose_a_row(): void
    {
        $this->keep(self::statsFile(version: 6));

        $page = $this->units('&unit=tank');
        $this->assertSame('tank 5 2 3 400 200 3,000 1,500 0.80', self::rows($page)['tank']);
        $this->assertStringNotContainsString('data-unit-matchups', $page);
    }

    public function test_a_file_with_no_team_unit_types_says_so(): void
    {
        $file = self::statsFile(version: 1);
        unset($file['kills'], $file['teamUnitTypes']);
        $this->keep($file);

        $this->get('/replays/'.self::SF.'?tab=units')->assertOk()->assertSee("This replay's stats file has no figures by unit type.", false);
    }

    public function test_the_tab_is_offered_only_with_a_stats_file(): void
    {
        $this->get('/replays/'.self::SF)->assertOk()->assertDontSee('?tab=units', false);
        $this->get('/replays/'.self::SF.'?tab=units')->assertOk()->assertDontSee('data-unit-stats', false)->assertSee('Headline figures');

        $this->keep(self::statsFile());
        $this->get('/replays/'.self::SF)->assertOk()->assertSee('?tab=units', false);
    }

    public function test_a_known_unit_links_to_its_catalogue_page_with_its_name_and_buildpic(): void
    {
        $this->keep(self::statsFile());
        $game = DB::table('replay')->where('game_id', self::SF)->value('game');
        DB::table('game')->insert($this->gameRow('dddddddd-0000-4000-8000-000000000002', 'SF', ['display_name' => $game]));
        $now = '2026-10-01 10:00:00.000000';
        DB::table('game_unit')->insert([
            'game_id' => 'dddddddd-0000-4000-8000-000000000002', 'unit_name' => 'tank', 'full_name' => 'Heavy Tank', 'build_options' => '[]', 'stats' => '{}',
            'facts_digest' => 'd', 'morph_targets' => '[]', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('asset')->insert([
            'id' => 'cccccccc-0000-4000-8000-000000000098', 'game' => 'SF', 'unit_name' => 'tank', 'variant' => 'buildpic',
            'source_hash' => 'raw', 'hash' => str_repeat('8', 64), 'encode_profile' => 'webp', 'path' => 'units/tank.webp',
            'origin' => 'extracted', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 64, 'height' => 64,
            'source_archive' => 'sf', 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $page = $this->units('&unit=tower');
        $this->assertMatchesRegularExpression('#<tr data-unit-row="tank".*?<img src="[^"]*units/tank\.webp".*?<a href="/games/SF/units/tank"[^>]*>Heavy Tank</a>#s', $page);
        // The catalogue has no tower, so its name is not a link.
        $this->assertMatchesRegularExpression('#<tr data-unit-row="tower".*?<span class="min-w-0 break-words">tower</span>#s', $page);
        // The chosen row's lists link the same way.
        $this->assertSame('What it killed Picture Unit Kills Value killed Damage Heavy Tank 1 100 800', self::matchups($page, 'killed'));
    }

    public function test_a_matchups_part_that_does_not_add_up_is_refused(): void
    {
        $bad = function (callable $change): string {
            $file = self::statsFile();
            $change($file);

            return MatchStats::read(gzencode(json_encode($file)));
        };
        $this->assertSame('matchups.damage holds something other than a whole number.', $bad(function (&$f) {
            $f['matchups']['damage'][0] = 1.5;
        }));
        $this->assertSame("matchups.damage is not a list as long as the table's other columns.", $bad(function (&$f) {
            $f['matchups']['damage'] = [1];
        }));
        $this->assertSame('matchups.targetType 4 is not a row of unitTypes.', $bad(function (&$f) {
            $f['matchups']['targetType'][0] = 4;
        }));
        $this->assertSame("matchups's columns are not all the same length.", $bad(function (&$f) {
            $f['matchups']['kills'] = [1];
        }));
        $this->assertSame([2000, 1000, 800, 1500], MatchStats::read(gzencode(json_encode(self::statsFile())))->matchups()['damage']);
    }
}
