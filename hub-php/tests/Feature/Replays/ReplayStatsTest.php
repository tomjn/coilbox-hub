<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MatchStats;
use App\Domain\Replays\ReplayAnalyses;
use App\Domain\Replays\ReplayModeration;
use App\Domain\Replays\ReplayStats;
use App\Domain\Replays\RunnerKeys;
use App\Jobs\CheckReplayStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * Match stats files (#900), for the real SplinterFaction replay on Tumult with
 * its real analysis kept. The files are written here by hand from Coilbox's
 * `docs/reference/match-stats-format.md`, with the unit counts the analysis
 * log has: team 0 made 71 units and lost 6, and team 1 made 1 and lost 1. Its
 * game over line is at frame 15054.
 */
class ReplayStatsTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const BOB = '22222222-2222-2222-2222-222222222222';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->replayMirror();
        Queue::fake();
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::SF)->value('state'));
    }

    /** Keeps the real analysis through the real check. */
    private function analysed(): void
    {
        $events = file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.events.jsonl'));
        $id = DB::table('replay_analysis_submission')->insertGetId([
            'game_id' => self::SF, 'user_id' => self::USER, 'logger_version' => 6, 'sha256' => hash('sha256', $events),
            'size' => strlen($events), 'events' => $events, 'state' => 'checking', 'sent_at' => '2026-11-26 10:00:00.000000',
        ]);
        $this->assertSame('kept', ReplayAnalyses::check($id));
    }

    private function tracked(): void
    {
        DB::table('replay_track')->insert([
            'game_id' => self::SF, 'format_version' => 1, 'state' => 'listed', 'uploader' => self::USER,
            'sha256' => str_repeat('a', 64), 'size' => 100, 'upload_mirror_id' => 'jj-darkstars',
            'upload_id' => '44444444-4444-4444-8444-444444444444', 'recorder_version' => 5,
            'created_at' => '2026-11-26 09:00:00', 'updated_at' => '2026-11-26 09:00:00',
        ]);
    }

    /**
     * A version 1 file. Each unit is started and finished on its own frame,
     * and the first of a team's units die. Gaia, team 2, makes one unit,
     * which nothing checks.
     *
     * @param  array<int, array{0: int, 1: int}>  $counts  units made and lost by team
     * @return array<string, mixed>
     */
    private static function stats(array $counts = [0 => [71, 6], 1 => [1, 1], 2 => [1, 0]]): array
    {
        $rows = ['frame' => [], 'team' => [], 'type' => [], 'why' => [], 'built' => [], 'building' => []];
        $add = function (int $frame, int $team, int $why, int $built, int $building) use (&$rows) {
            foreach (['frame' => $frame, 'team' => $team, 'type' => 0, 'why' => $why, 'built' => $built, 'building' => $building] as $column => $cell) {
                $rows[$column][] = $cell;
            }
        };
        foreach ($counts as $team => [$made, $lost]) {
            for ($i = 0; $i < $made; $i++) {
                $add($i, $team, MatchStats::STARTED, 0, 1);
                $add($i, $team, MatchStats::FINISHED, 1, -1);
            }
            for ($i = 0; $i < $lost; $i++) {
                $add(1000 + $i, $team, MatchStats::LOST, -1, 0);
            }
        }
        $samples = intdiv(15054 - 0, 30) + 1;
        $classes = ['economy', 'defence', 'offence', 'factory', 'builder', 'intelligence', 'transport', 'unclassified'];
        $alive = array_fill(0, 3, array_fill(0, count($classes), array_fill(0, $samples, 0)));
        $production = array_fill(0, 3, array_fill(0, $samples, 0));

        return [
            'statsVersion' => 1, 'gameId' => self::SF, 'loggerVersion' => 6, 'recorderVersion' => 5, 'framesPerSecond' => 30,
            'firstFrame' => 0, 'lastFrame' => 15054, 'missing' => [],
            'unitTypes' => ['name' => ['sfcom'], 'class' => ['builder'], 'metal' => [1000], 'energy' => [null], 'icon' => ['commander']],
            'composition' => $rows,
            'value' => [
                'step' => 30, 'classes' => $classes, 'teams' => [0, 1, 2],
                'alive' => ['metal' => $alive, 'energy' => $alive], 'production' => ['metal' => $production, 'energy' => $production],
            ],
        ];
    }

    /** @param array<string, mixed> $stats */
    private static function gzip(array $stats): string
    {
        return gzencode(json_encode($stats));
    }

    /** @param array<string, mixed>|string|null $stats a file, or the gzip bytes */
    private function send(array|string|null $stats = null, ?int $version = null, ?string $authorization = null): TestResponse
    {
        $stats ??= self::stats();
        $bytes = is_string($stats) ? $stats : self::gzip($stats);
        $version ??= is_array($stats) ? $stats['statsVersion'] : 1;

        return $this->call('POST', '/api/v1/replays/'.self::SF.'/stats', [], [], [], ['HTTP_AUTHORIZATION' => $authorization ?? 'Bearer '.$this->hubToken(self::USER), 'CONTENT_TYPE' => 'application/json'],
            json_encode(['stats_version' => $version, 'file' => base64_encode($bytes)]));
    }

    /** Sends a file and runs its check, answering the submission's row. */
    private function checked(array|string|null $stats = null, ?int $version = null, ?string $authorization = null): object
    {
        $id = $this->send($stats, $version, $authorization)->assertStatus(202)->json('stats.id');
        (new CheckReplayStats($id))->handle();

        return DB::table('replay_stats_submission')->where('id', $id)->first();
    }

    public function test_a_file_whose_counts_match_the_analysis_is_kept_and_served_by_its_hash(): void
    {
        $this->analysed();
        $this->tracked();
        $bytes = self::gzip(self::stats());

        $this->send($bytes)->assertStatus(202)
            ->assertJson(['stats' => ['game_id' => self::SF, 'stats_version' => 1, 'state' => 'checking', 'reason' => null]]);
        Queue::assertPushed(CheckReplayStats::class);
        $id = DB::table('replay_stats_submission')->value('id');
        $this->assertSame('kept', ReplayStats::check($id));

        $kept = DB::table('replay_stats')->where('game_id', self::SF)->first();
        $this->assertSame(hash('sha256', $bytes), $kept->sha256);
        $this->assertSame($bytes, (string) $kept->file);
        $this->assertNull(DB::table('replay_stats_submission')->where('id', $id)->value('file'));

        $url = '/api/v1/replays/'.self::SF.'/stats/'.$kept->sha256;
        $gzipped = $this->get($url, ['Accept-Encoding' => 'gzip, br'])->assertOk()
            ->assertHeader('Content-Encoding', 'gzip')->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame($bytes, $gzipped->getContent());
        $this->assertStringContainsString('immutable', $gzipped->headers->get('Cache-Control'));
        $plain = $this->get($url, ['Accept-Encoding' => 'identity'])->assertOk();
        $this->assertFalse($plain->headers->has('Content-Encoding'));
        $this->assertSame(self::stats(), json_decode($plain->getContent(), true));
        $this->get('/api/v1/replays/'.self::SF.'/stats/'.str_repeat('0', 64))->assertNotFound()->assertJson(['reason' => 'not_found']);

        $stats = MatchStats::kept(self::SF);
        $this->assertSame([1, self::SF, 6, 5, 30, 0, 15054], [$stats->statsVersion(), $stats->gameId(), $stats->loggerVersion(),
            $stats->recorderVersion(), $stats->framesPerSecond(), $stats->firstFrame(), $stats->lastFrame()]);
        $this->assertSame(['sfcom'], $stats->unitTypes()['name']);
        $this->assertSame([0 => ['created' => 71, 'destroyed' => 6], 1 => ['created' => 1, 'destroyed' => 1], 2 => ['created' => 1, 'destroyed' => 0]], $stats->unitCounts());
        $this->assertSame([0, 1, 2], $stats->value()['teams']);
    }

    public function test_a_runner_key_sends_a_file_as_its_account(): void
    {
        $this->analysed();
        $this->tracked();
        $this->hubToken(self::BOB);
        $key = RunnerKeys::create(self::BOB, 'attic-1');

        $row = $this->checked(authorization: 'Bearer '.$key);

        $this->assertSame(['kept', self::BOB], [$row->state, $row->user_id]);
    }

    public function test_a_file_whose_counts_disagree_with_the_analysis_is_refused(): void
    {
        $this->analysed();
        $this->tracked();

        $made = $this->checked(self::stats([0 => [70, 6], 1 => [1, 1]]));
        $lost = $this->checked(self::stats([0 => [71, 6], 1 => [1, 0]]));

        $this->assertSame(['refused', 'count_mismatch'], [$made->state, $made->reason]);
        $this->assertStringContainsString('70 started rows for team 0', $made->detail);
        $this->assertSame(['refused', 'count_mismatch'], [$lost->state, $lost->reason]);
        $this->assertNull($made->file);
        $this->assertSame(0, DB::table('replay_stats')->count());
    }

    public function test_a_replaced_row_counts_as_a_loss(): void
    {
        $this->analysed();
        $this->tracked();
        $stats = self::stats();
        $last = array_key_last($stats['composition']['why']);
        $stats['composition']['why'][$last] = MatchStats::REPLACED;

        $this->assertSame('kept', $this->checked($stats)->state);
    }

    public function test_a_file_for_a_replay_with_no_analysis_or_no_track_is_answered_409(): void
    {
        $this->send()->assertStatus(409)->assertJson(['reason' => 'no_analysis']);
        $this->analysed();
        $this->send()->assertStatus(409)->assertJson(['reason' => 'no_track']);
        $this->tracked();
        $this->send()->assertStatus(202);
        $this->assertSame(1, DB::table('replay_stats_submission')->count());
    }

    public function test_a_file_for_a_replay_the_hub_does_not_list_is_answered_404(): void
    {
        $this->call('POST', '/api/v1/replays/'.str_repeat('a', 32).'/stats', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::USER), 'CONTENT_TYPE' => 'application/json'],
            json_encode(['stats_version' => 1, 'file' => base64_encode(self::gzip(self::stats()))]))
            ->assertStatus(404)->assertJson(['reason' => 'not_listed']);
    }

    public function test_an_older_version_is_answered_older_and_a_newer_or_equal_one_replaces_the_kept_file(): void
    {
        $this->analysed();
        $this->tracked();
        $two = self::stats();
        $two['statsVersion'] = 2;
        $first = $this->checked($two);

        $older = $this->checked(self::stats());

        $this->assertSame('kept', $first->state);
        $this->assertSame(['older', null], [$older->state, $older->reason]);
        $this->assertSame((int) $first->id, (int) DB::table('replay_stats')->value('submission_id'));

        $two['lastFrame'] = 15053;
        $again = $this->checked($two);

        $this->assertSame('kept', $again->state);
        $this->assertSame((int) $again->id, (int) DB::table('replay_stats')->value('submission_id'));
        $this->assertSame('older', DB::table('replay_stats_submission')->where('id', $first->id)->value('state'));
    }

    /** A version 2 file: the version 1 parts and one kill, by team 1's unit of team 0's. */
    private static function version2(): array
    {
        return [...self::stats(), 'statsVersion' => 2,
            'kills' => ['frame' => [1000], 'unit' => [5], 'type' => [0], 'team' => [0], 'killer' => [9], 'killerType' => [0], 'killerTeam' => [1], 'metal' => [1000], 'energy' => [0]],
            'teamUnitTypes' => ['team' => [0, 1], 'type' => [0, 0], 'built' => [71, 1], 'lost' => [6, 1], 'kills' => [0, 1],
                'killedMetal' => [0, 1000], 'killedEnergy' => [0, 0], 'damageDealt' => [0, 3000], 'damageTaken' => [3000, 0]],
        ];
    }

    public function test_a_version_2_file_is_read_with_its_kills_and_team_unit_types(): void
    {
        $this->analysed();
        $this->tracked();
        $stats = self::version2();
        $stats['kills']['killer'][] = null;
        $stats['kills']['killerType'][] = null;
        $stats['kills']['killerTeam'][] = null;
        foreach (['frame' => 1001, 'unit' => 6, 'type' => 0, 'team' => 0, 'metal' => 0, 'energy' => 0] as $column => $cell) {
            $stats['kills'][$column][] = $cell;
        }

        $this->assertSame('kept', $this->checked($stats)->state);

        $kept = MatchStats::kept(self::SF);
        $this->assertSame(2, $kept->statsVersion());
        $this->assertSame([9, null], $kept->kills()['killer']);
        $this->assertSame([1, null], $kept->kills()['killerTeam']);
        $this->assertSame([0, 1000], $kept->teamUnitTypes()['killedMetal']);
        $this->assertNull(MatchStats::read(self::gzip(self::stats()))->kills());
    }

    public function test_a_version_2_file_with_a_bad_kills_table_is_refused(): void
    {
        $this->analysed();
        $this->tracked();
        $badType = self::version2();
        $badType['kills']['killerType'] = [3];
        $nullTeam = self::version2();
        $nullTeam['teamUnitTypes']['team'] = [0, null];

        $this->assertStringContainsString('kills.killerType 3 is not a row of unitTypes', $this->checked($badType)->detail);
        $this->assertStringContainsString('teamUnitTypes.team holds something other than a whole number.', $this->checked($nullTeam)->detail);
    }

    public function test_a_version_3_file_is_read_with_its_mobile_column(): void
    {
        $this->analysed();
        $this->tracked();
        $stats = self::version2();
        $stats['statsVersion'] = 3;
        $stats['unitTypes']['mobile'] = [true];

        $this->assertSame('kept', $this->checked($stats)->state);

        $this->assertSame([true], MatchStats::kept(self::SF)->unitTypes()['mobile']);
        // An older file has no column, so which types move is unknown.
        $this->assertArrayNotHasKey('mobile', MatchStats::read(self::gzip(self::version2()))->unitTypes());
    }

    public function test_a_version_3_file_with_a_bad_mobile_column_is_refused(): void
    {
        $this->analysed();
        $this->tracked();
        $stats = self::version2();
        $stats['statsVersion'] = 3;
        $short = $stats;
        $short['unitTypes']['mobile'] = [];
        $notBool = $stats;
        $notBool['unitTypes']['mobile'] = [1];

        $this->assertStringContainsString("unitTypes.mobile is not a list as long as the table's other columns.", $this->checked($short)->detail);
        $this->assertStringContainsString('unitTypes.mobile holds something other than true or false.', $this->checked($notBool)->detail);
    }

    /**
     * A version 8 file whose awards differ from the ones the hub works out
     * from the analysis, which give team 0 most metal produced and team 1
     * most damage taken. Its last row is an award the hub does not know.
     */
    private static function version8(): array
    {
        return [...self::version2(), 'statsVersion' => 8,
            'awards' => [
                'award' => ['produced', 'damageTaken', 'noKill', 'futureAward'],
                'place' => [1, 1, 1, 1], 'team' => [1, 0, 1, 0], 'score' => [1234.56, 4200.4, 61.5, 7],
                'unpriced' => 3,
            ],
        ];
    }

    public function test_a_version_8_file_is_read_with_its_awards(): void
    {
        $this->analysed();
        $this->tracked();

        $this->assertSame('kept', $this->checked(self::version8())->state);

        $awards = MatchStats::kept(self::SF)->awards();
        $this->assertSame(['produced', 'damageTaken', 'noKill', 'futureAward'], $awards['award']);
        $this->assertSame([1234.56, 4200.4, 61.5, 7], $awards['score']);
        $this->assertSame(3, $awards['unpriced']);
        $this->assertNull(MatchStats::read(self::gzip(self::version2()))->awards());
    }

    public function test_a_version_8_file_with_a_bad_awards_part_is_refused(): void
    {
        $this->analysed();
        $this->tracked();
        $short = self::version8();
        $short['awards']['score'] = [1];
        $place = self::version8();
        $place['awards']['place'][0] = 0;
        $score = self::version8();
        $score['awards']['score'][0] = '12';
        $unpriced = self::version8();
        unset($unpriced['awards']['unpriced']);

        $this->assertStringContainsString("awards's columns are not all the same length.", $this->checked($short)->detail);
        $this->assertStringContainsString('awards.place holds something other than a whole number from 1 up.', $this->checked($place)->detail);
        $this->assertStringContainsString('awards.score holds something other than a number or null.', $this->checked($score)->detail);
        $this->assertStringContainsString('awards.unpriced is not a whole number from 0 up.', $this->checked($unpriced)->detail);
    }

    public function test_a_replay_with_a_version_8_file_shows_the_files_awards(): void
    {
        $this->analysed();
        $this->tracked();
        $this->assertSame('kept', $this->checked(self::version8())->state);

        $this->get('/replays/'.self::SF)->assertOk()
            ->assertSeeInOrder(['Awards', 'Most metal produced', 'Enemy (AI)', '1,235 metal', 'Most damage taken', 'Player', '4,200 damage', 'Longest time without a kill', 'Enemy (AI)', '1:02'])
            ->assertDontSee('9,364 metal')
            ->assertDontSee('futureAward')
            ->assertSee('3 enemy units destroyed have no known cost and count nothing.');
    }

    public function test_a_replay_with_a_version_7_file_or_no_awards_part_shows_the_awards_worked_out_here(): void
    {
        $this->analysed();
        $this->tracked();
        $older = self::version8();
        $older['statsVersion'] = 7;
        unset($older['awards']);
        $missing = self::version8();
        $missing['missing'] = ['awards'];
        unset($missing['awards']);

        foreach ([$older, $missing] as $file) {
            DB::table('replay_stats')->delete();
            $this->assertSame('kept', $this->checked($file)->state);
            $this->get('/replays/'.self::SF)->assertOk()
                ->assertSeeInOrder(['Awards', 'Most metal produced', 'Player', '9,364 metal', 'Most damage taken', 'Enemy (AI)', '8,850 damage'])
                ->assertSee('One enemy unit destroyed has no known cost and counts nothing.')
                ->assertDontSee('1,235 metal');
        }
    }

    /**
     * A version 9 file. Side 0 detected team 1's solar on radar at frame 600,
     * saw it at 900, and saw its start unit at 1800. Side 1 had team 0's solar
     * on radar at 1200 and never saw anything of team 0's.
     */
    private static function version9(): array
    {
        $file = [...self::version8(), 'statsVersion' => 9];
        $file['unitTypes'] = ['name' => ['sfcom', 'sfsolar'], 'class' => ['builder', 'economy'], 'metal' => [1000, 150], 'energy' => [null, 0], 'icon' => ['commander', 'energy']];
        $file['scouting'] = [
            'types' => ['side' => [0, 0, 1, 1], 'type' => [0, 1, 0, 1], 'seen' => [1800, 900, null, null], 'radar' => [1800, 600, null, 1200]],
            'teams' => ['side' => [0, 1], 'team' => [1, 0], 'startUnit' => [1800, null], 'building' => [900, null]],
        ];

        return $file;
    }

    public function test_a_version_9_file_is_read_with_its_scouting(): void
    {
        $this->analysed();
        $this->tracked();

        $this->assertSame('kept', $this->checked(self::version9())->state);

        $scouting = MatchStats::kept(self::SF)->scouting();
        $this->assertSame([1800, 900, null, null], $scouting['types']['seen']);
        $this->assertSame([1800, 600, null, 1200], $scouting['types']['radar']);
        $this->assertSame([1800, null], $scouting['teams']['startUnit']);
        $this->assertNull(MatchStats::read(self::gzip(self::version8()))->scouting());
    }

    public function test_a_version_9_file_with_a_bad_scouting_part_is_refused(): void
    {
        $this->analysed();
        $this->tracked();
        $short = self::version9();
        $short['scouting']['types']['radar'] = [1];
        $type = self::version9();
        $type['scouting']['types']['type'][0] = 2;
        $frame = self::version9();
        $frame['scouting']['teams']['building'][0] = '900';
        $side = self::version9();
        $side['scouting']['teams']['side'][0] = null;

        $this->assertStringContainsString("scouting.types's columns are not all the same length.", $this->checked($short)->detail);
        $this->assertStringContainsString('scouting.types.type 2 is not a row of unitTypes.', $this->checked($type)->detail);
        $this->assertStringContainsString('scouting.teams.building holds something other than a whole number or null.', $this->checked($frame)->detail);
        $this->assertStringContainsString('scouting.teams.side holds something other than a whole number.', $this->checked($side)->detail);
    }

    public function test_the_summary_lists_when_each_side_first_detected_or_saw_each_enemy_unit_type_earliest_first(): void
    {
        $this->analysed();
        $this->tracked();
        $this->assertSame('kept', $this->checked(self::version9())->state);

        $page = $this->get('/replays/'.self::SF)->assertOk();
        $page->assertSeeInOrder(['Scouting', 'Team 1', 'Player', 'Enemy (AI)', '1:00', '0:30', 'sfsolar', 'Detected', '0:20', 'Seen', '0:30', 'sfcom', 'Seen', '1:00', 'Team 2', 'Enemy (AI)', 'Player', 'Never', 'Never', 'sfsolar', 'Detected', '0:40'])
            ->assertDontSee('Saw no enemy units.');
        // Each time opens the page at its minute, viewed as the side that saw it.
        $page->assertSee('href="/replays/'.self::SF.'?minutes=0.5&amp;as=1#replay-map" data-moment-seek data-frame="900" data-side="0"', false);
    }

    public function test_a_file_with_no_scouting_part_shows_no_scouting_block(): void
    {
        $this->analysed();
        $this->tracked();
        $missing = self::version9();
        $missing['missing'] = ['scouting'];
        unset($missing['scouting']);

        foreach ([self::version8(), $missing] as $file) {
            DB::table('replay_stats')->delete();
            $this->assertSame('kept', $this->checked($file)->state);
            $this->get('/replays/'.self::SF)->assertOk()->assertSee('Awards')->assertDontSee('Scouting');
        }
    }

    public function test_recorded_awards_win_over_the_files(): void
    {
        DB::table('replay')->where('game_id', self::SF)->update(['extra' => json_encode(['bar.awards' => [['name' => 'sleep', 'team' => 1, 'value' => 30]]])]);
        $this->analysed();
        $this->tracked();
        $this->assertSame('kept', $this->checked(self::version8())->state);

        $this->get('/replays/'.self::SF)->assertOk()
            ->assertSee('Longest time without a kill')
            ->assertSee('As SplinterFaction recorded them in the replay.')
            ->assertDontSee('Most metal produced')
            ->assertDontSee('1,235 metal');
    }

    public function test_a_newer_version_with_parts_this_reader_does_not_know_is_kept_whole(): void
    {
        $this->analysed();
        $this->tracked();
        $stats = self::version2();
        $stats['statsVersion'] = MatchStats::VERSION + 1;
        $stats['futurePart'] = ['frame' => [10], 'winner' => [0]];
        $stats['missing'] = ['battles'];
        $stats['composition']['extra'] = [1];

        $this->assertSame('kept', $this->checked($stats)->state);

        $kept = MatchStats::kept(self::SF);
        $this->assertSame(MatchStats::VERSION + 1, $kept->statsVersion());
        $this->assertSame(['battles'], $kept->missing());
        $this->assertArrayNotHasKey('extra', $kept->composition());
        $this->assertSame([9], $kept->kills()['killer']);
        $sha256 = DB::table('replay_stats')->value('sha256');
        $this->assertSame(['frame' => [10], 'winner' => [0]],
            json_decode($this->get('/api/v1/replays/'.self::SF.'/stats/'.$sha256)->getContent(), true)['futurePart']);
    }

    public function test_a_file_that_does_not_read_or_names_another_game_is_refused(): void
    {
        $this->analysed();
        $this->tracked();
        $wrongGame = self::stats();
        $wrongGame['gameId'] = str_repeat('b', 32);
        $uneven = self::stats();
        array_pop($uneven['composition']['built']);
        $badType = self::stats();
        $badType['composition']['type'][0] = 1;
        $shortValue = self::stats();
        array_pop($shortValue['value']['production']['energy'][1]);
        $noComposition = self::stats();
        unset($noComposition['composition']);
        $noComposition['missing'] = ['composition'];
        $noRate = self::stats();
        $noRate['framesPerSecond'] = 0;

        $cases = [
            'unreadable' => [json_encode(self::stats()), 'not gzip'],
            'unreadable ' => [gzencode('[1, 2]'), 'not one JSON object'],
            'unreadable     ' => [substr(self::gzip(self::stats()), 0, -20), 'does not unpack'],
            'wrong_game' => [$wrongGame, 'bbbb'],
            'unreadable  ' => [$uneven, 'not all the same length'],
            'unreadable   ' => [$badType, 'composition.type 1 is not a row of unitTypes'],
            'unreadable    ' => [$shortValue, '502'],
            'unreadable      ' => [$noRate, 'framesPerSecond is 0'],
            'no_composition' => [$noComposition, 'no composition'],
        ];
        foreach ($cases as $reason => [$stats, $detail]) {
            $row = $this->checked($stats, 1);
            $this->assertSame(['refused', trim($reason)], [$row->state, $row->reason], $reason);
            $this->assertStringContainsString($detail, $row->detail, $reason);
        }

        $mismatch = $this->checked(self::stats(), 2);
        $this->assertSame('version_mismatch', $mismatch->reason);
    }

    public function test_a_file_unpacking_past_the_limit_is_refused(): void
    {
        $this->analysed();
        $this->tracked();
        $stats = self::stats();
        $stats['padding'] = str_repeat('x', MatchStats::MAX_JSON_BYTES);

        $row = $this->checked($stats);

        $this->assertSame(['refused', 'unreadable'], [$row->state, $row->reason]);
        $this->assertStringContainsString('more than', $row->detail);
    }

    public function test_the_same_sender_sending_again_is_answered_with_the_first(): void
    {
        $this->analysed();
        $this->tracked();
        $first = $this->checked();

        $this->send()->assertStatus(200)->assertJson(['stats' => ['id' => $first->id, 'state' => 'kept']]);
        $this->assertSame(1, DB::table('replay_stats_submission')->count());
    }

    public function test_a_check_that_fails_on_every_try_is_refused(): void
    {
        $this->analysed();
        $this->tracked();
        $id = $this->send()->json('stats.id');

        (new CheckReplayStats($id))->failed(new \RuntimeException('database gone'));

        $row = DB::table('replay_stats_submission')->where('id', $id)->first();
        $this->assertSame(['refused', 'check_failed'], [$row->state, $row->reason]);
    }

    public function test_bad_requests_and_signed_out_senders_are_refused(): void
    {
        $this->analysed();
        $this->tracked();
        $post = fn (string $body, array $server = []) => $this->call('POST', '/api/v1/replays/'.self::SF.'/stats', [], [], [],
            $server + ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::USER), 'CONTENT_TYPE' => 'application/json'], $body);

        $post(json_encode(['stats_version' => 1, 'file' => base64_encode('x')]), ['HTTP_AUTHORIZATION' => ''])->assertStatus(401);
        $post('[1]')->assertStatus(400)->assertJson(['reason' => 'bad_request']);
        $post(json_encode(['stats_version' => 0, 'file' => base64_encode('x')]))->assertStatus(400);
        $post(json_encode(['stats_version' => '1', 'file' => base64_encode('x')]))->assertStatus(400);
        $post(json_encode(['stats_version' => 1, 'file' => 'not base64!']))->assertStatus(400);
        $post(json_encode(['stats_version' => 1]))->assertStatus(400);
        $this->call('POST', '/api/v1/replays/NOTHEX/stats', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::USER)], '{}')->assertStatus(400);
        $this->assertSame(0, DB::table('replay_stats_submission')->count());
    }

    public function test_removing_the_replay_deletes_its_files(): void
    {
        $this->analysed();
        $this->tracked();
        $this->checked();
        $this->send(self::stats([0 => [1, 1]]), authorization: 'Bearer '.$this->hubToken(self::BOB));
        $sha256 = DB::table('replay_stats')->value('sha256');

        $this->assertTrue(ReplayModeration::remove(self::SF, array_key_first(ReplayModeration::REASONS), self::USER));

        $this->assertSame(0, DB::table('replay_stats')->count());
        $this->assertSame(0, DB::table('replay_stats_submission')->count());
        $this->get('/api/v1/replays/'.self::SF.'/stats/'.$sha256)->assertNotFound();
    }
}
