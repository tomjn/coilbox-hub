<?php

namespace Tests\Feature\Replays;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * What players drew on the map (#899), over the real Beyond All Reason replay
 * put through the real check. Its file holds two unlabelled points. The test
 * adds a labelled point, a line and an erase that reaches the line.
 */
class ReplayMapDrawingsTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const VIEWER = 'aaaaaaaa-0000-4000-8000-00000000000a';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'],
            'hub.mirrors.next_secret_key' => '',
            'app.url' => 'https://hub.test',
        ]);
        $this->replayMirror();
        Queue::fake();
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    /** Player 2 is ex0rc1st on team 2, and player 6 is a spectator. */
    private function checked(): void
    {
        $bytes = self::withDrawings('bar-tangerine', [
            [300, 2, 'point', 1000, 1000, 'Push here'],
            [600, 2, 'line', 3000, 3000, 4000, 4000],
            // A spectator's erase does not reach a player's drawing.
            [800, 6, 'erase', 3000, 3000],
            [900, 2, 'erase', 3050, 3000],
        ]);
        $this->uploaded(self::BAR, 'bar-tangerine', self::summary('bar-tangerine'), 'Charlson', bytes: $bytes);
        $this->check(self::BAR);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::BAR)->value('state'));
        $now = '2026-11-26 10:00:00.000000';
        DB::table('replay_track')->insert([
            'game_id' => self::BAR, 'format_version' => 1, 'state' => 'listed', 'uploader' => self::USER, 'sha256' => str_repeat('f', 64),
            'size' => 100, 'upload_mirror_id' => 'jj-darkstars', 'upload_id' => '44444444-4444-4444-8444-444444444444',
            'recorder_version' => 1, 'created_at' => $now, 'updated_at' => $now, 'checked_at' => $now,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        return DB::table('replay_drawing')->where('game_id', self::BAR)->orderBy('seq')->get()
            ->map(fn ($d) => [
                (int) $d->frame, (int) $d->player, $d->team === null ? null : (int) $d->team, (bool) $d->spectator, $d->kind,
                [(int) $d->x1, (int) $d->z1, $d->x2 === null ? null : (int) $d->x2, $d->z2 === null ? null : (int) $d->z2],
                $d->label, $d->erased_frame === null ? null : (int) $d->erased_frame,
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function mapDrawings(string $html): array
    {
        $this->assertSame(1, preg_match('/data-drawings="([^"]*)"/', $html, $m));

        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    }

    public function test_the_check_keeps_points_lines_and_what_an_erase_took_off(): void
    {
        $this->checked();

        $this->assertSame([
            [300, 2, 2, false, 'point', [1000, 1000, null, null], 'Push here', null],
            [600, 2, 2, false, 'line', [3000, 3000, 4000, 4000], null, 900],
            [8026, 2, 2, false, 'point', [6756, 5459, null, null], '', null],
            [18457, 4, 4, false, 'point', [4754, 6998, null, null], '', null],
        ], self::rows());
        $this->assertNotNull(DB::table('replay')->where('game_id', self::BAR)->value('drawings_at'));

        $page = $this->get('/replays/'.self::BAR)->assertOk();
        $drawings = $this->mapDrawings($page->getContent());
        $colour = DB::table('replay_team')->where('game_id', self::BAR)->where('team', 2)->value('colour');
        $this->assertSame(
            ['frame' => 300, 'until' => null, 'colour' => $colour, 'kind' => 'point', 'x1' => 1000, 'z1' => 1000, 'x2' => null, 'z2' => null, 'label' => 'Push here'],
            $drawings[0],
        );
        $this->assertSame([600, 900, 'line', null], [$drawings[1]['frame'], $drawings[1]['until'], $drawings[1]['kind'], $drawings[1]['label']]);
        $this->assertCount(4, $drawings);

        // Only the labelled point is listed with the chat.
        $this->get('/replays/'.self::BAR.'?tab=events&show=chat')->assertOk()->assertSee('ex0rc1st marked the map: Push here');
    }

    /** The unit map's key replaced the paragraph beside the map (#952). Its drawing entry shows only for a replay with drawings. */
    public function test_the_key_has_a_drawing_entry_only_for_a_replay_with_drawings(): void
    {
        $this->checked();

        $html = $this->get('/replays/'.self::BAR)->assertOk()->assertSee('data-drawing-key', false)->getContent();
        $this->assertStringNotContainsString('data-units-view', $html);
        $this->assertStringNotContainsString('Grey squares are wrecks', $html);
        $this->assertStringNotContainsString('Lines and points players drew on the map', $html);

        DB::table('replay_drawing')->where('game_id', self::BAR)->delete();
        $this->get('/replays/'.self::BAR)->assertOk()->assertSee('data-replay-units', false)->assertDontSee('data-drawing-key', false);
    }

    public function test_a_moderator_hides_a_label_and_it_is_not_shown(): void
    {
        $this->checked();
        $events = '/replays/'.self::BAR.'?tab=events&show=chat';

        $this->moderator()->get($events)->assertOk()->assertSee('this label');
        // Somebody who is not a moderator sees no hide button and cannot hide.
        $this->as(self::VIEWER)->get($events)->assertOk()->assertSee('Push here')->assertDontSee('this label');
        $this->as(self::VIEWER)->post('/moderation/replays/label', ['game_id' => self::BAR, 'seq' => '0']);
        $this->assertSame(0, DB::table('replay_drawing')->whereNotNull('hidden_at')->count());

        $this->moderator()->post('/moderation/replays/label', ['game_id' => self::BAR, 'seq' => '0'])->assertRedirect($events);
        $this->assertSame(self::MODERATOR, DB::table('replay_drawing')->where('seq', 0)->value('hidden_by'));

        $this->get($events)->assertOk()->assertDontSee('Push here');
        $page = $this->get('/replays/'.self::BAR)->assertOk();
        $this->assertStringNotContainsString('Push here', $page->getContent());
        // The point stays on the map without its label.
        $point = $this->mapDrawings($page->getContent())[0];
        $this->assertSame([300, 'point', null], [$point['frame'], $point['kind'], $point['label']]);

        // A line has no label to hide.
        $this->moderator()->post('/moderation/replays/label', ['game_id' => self::BAR, 'seq' => '1']);
        $this->assertNull(DB::table('replay_drawing')->where('seq', 1)->value('hidden_at'));
    }

    public function test_removing_the_replay_deletes_its_drawings(): void
    {
        $this->checked();
        $this->moderator()->post('/moderation/replays/remove', ['game_id' => self::BAR, 'reason' => 'harmful']);

        $this->assertSame('removed', DB::table('replay')->where('game_id', self::BAR)->value('state'));
        $this->assertSame(0, DB::table('replay_drawing')->count());
    }

    public function test_the_command_keeps_drawings_for_replays_checked_before_them(): void
    {
        $this->checked();
        DB::table('replay_drawing')->where('seq', 0)->update(['hidden_at' => '2026-11-27 10:00:00.000000', 'hidden_by' => self::MODERATOR]);
        $before = self::rows();
        DB::table('replay')->update(['drawings_at' => null]);
        DB::table('replay_drawing')->where('seq', '>', 0)->delete();

        $this->artisan('replays:map-drawings', ['--dry-run' => true])
            ->expectsOutput(self::BAR.' '.DB::table('replay')->value('map'))
            ->expectsOutput('Would read 1 replay.')->expectsOutput('Dry run: nothing was written.')->assertSuccessful();
        $this->assertSame(1, DB::table('replay_drawing')->count());

        $this->artisan('replays:map-drawings')->expectsOutput(self::BAR.': 4 drawings')->expectsOutput('Read 1 replay.')->assertSuccessful();
        $this->assertSame($before, self::rows());
        // A label a moderator hid stays hidden.
        $this->assertSame(self::MODERATOR, DB::table('replay_drawing')->where('seq', 0)->value('hidden_by'));

        // Every replay has its drawings now, so nothing is read.
        $this->artisan('replays:map-drawings')->expectsOutput('Read 0 replays.')->assertSuccessful();
    }

    private function as(string $userId): static
    {
        $this->hubToken($userId);

        return $this->withSession(['hub' => ['user_id' => $userId, 'aal' => 'aal1']]);
    }

    private function moderator(): static
    {
        return $this->as(self::MODERATOR);
    }
}
