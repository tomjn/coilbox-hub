<?php

namespace Tests\Unit\Games;

use App\Domain\Games\Page;
use App\Domain\Games\Query;
use App\Domain\Games\Sides;
use App\Domain\Games\Viewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\TestCase;

/**
 * Who sees a hidden game or release on the games listing, the releases list,
 * a game's page and its sides (#990). Somebody signed out and a signed in
 * stranger see neither. An owner sees their own. A moderator sees them all.
 */
class ViewerTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameUnitFacts;

    private const OWNER = '11111111-1111-1111-1111-111111111111';

    private const STRANGER = '22222222-2222-2222-2222-222222222222';

    private const SOMEBODY = '33333333-3333-3333-3333-333333333333';

    private const MODERATOR = '44444444-4444-4444-4444-444444444444';

    protected function setUp(): void
    {
        parent::setUp();
        $hidden = '2026-02-01T00:00:00Z';
        // SEEN is shown, with its newest release hidden.
        $this->insertGame('SEEN', ['owner_user_id' => self::OWNER]);
        $this->insertReleases('SEEN', [['version' => '1.0', 'last_seen_at' => '2026-01-01T00:00:00Z'], ['version' => '2.0', 'last_seen_at' => '2026-03-01T00:00:00Z']]);
        $this->hideRelease('SEEN', '2.0', $hidden);
        // HID is hidden, and so is a mutator of SEEN.
        $this->insertGame('HID', ['owner_user_id' => self::OWNER, 'hidden_at' => $hidden]);
        $this->insertReleases('HID', [['version' => '0.1']]);
        $this->insertUnits('HID', [['unit_name' => 'secret']]);
        $this->insertGame('HIDMUT', ['owner_user_id' => self::OWNER, 'hidden_at' => $hidden, 'base_game' => 'SEEN']);
        // MUT is shown and built on the hidden game.
        $this->insertGame('MUT', ['base_game' => 'HID']);
        // OTHER is somebody else's, with its newest release hidden.
        $this->insertGame('OTHER', ['owner_user_id' => self::SOMEBODY]);
        $this->insertReleases('OTHER', [['version' => '8.0', 'last_seen_at' => '2026-01-01T00:00:00Z'], ['version' => '9.0', 'last_seen_at' => '2026-03-01T00:00:00Z']]);
        $this->hideRelease('OTHER', '9.0', $hidden);
    }

    private function hideRelease(string $shortname, string $version, string $at): void
    {
        DB::table('game_version')->where('game_id', $this->gameId($shortname))->where('version', $version)
            ->update(['hidden_at' => Carbon::parse((string) $at)->utc()->format('Y-m-d H:i:s.u')]);
    }

    /** @return list<string> */
    private static function listed(Viewer $viewer): array
    {
        $names = array_column(Query::fetchGames($viewer)['games'], 'shortname');
        sort($names);

        return $names;
    }

    public function test_somebody_signed_out_sees_no_hidden_game_or_release(): void
    {
        $viewer = Viewer::anyone();

        $this->assertSame(['MUT', 'OTHER', 'SEEN'], self::listed($viewer));
        $this->assertSame(['seen' => ['1.0'], 'other' => ['8.0']], Query::fetchReleases($viewer));
        $this->assertNull(Page::loadGamePage('HID', $viewer));
        $this->assertNull(Page::loadGamePage('HIDMUT', $viewer));
        $this->assertSame('1.0', Page::loadGamePage('SEEN', $viewer)['release']);
        $this->assertSame('8.0', Page::loadGamePage('OTHER', $viewer)['release']);
        $this->assertSame([], Page::loadGamePage('SEEN', $viewer)['mutators']);
        $this->assertNull(Page::loadGamePage('MUT', $viewer)['base']);
        $this->assertSame([], Sides::loadGameSides(['HID'], $viewer));
        $this->assertSame([], Sides::sampleUnits(['HID'], viewer: $viewer));
    }

    public function test_the_default_viewer_is_somebody_signed_out(): void
    {
        $this->assertSame(['MUT', 'OTHER', 'SEEN'], array_values(array_map(fn (array $game) => $game['shortname'], Query::fetchGames()['games'])));
        $this->assertNull(Page::loadGamePage('HID'));
    }

    public function test_a_signed_in_stranger_sees_what_somebody_signed_out_sees(): void
    {
        $viewer = new Viewer(self::STRANGER);

        $this->assertSame(['MUT', 'OTHER', 'SEEN'], self::listed($viewer));
        $this->assertSame(['seen' => ['1.0'], 'other' => ['8.0']], Query::fetchReleases($viewer));
        $this->assertNull(Page::loadGamePage('HID', $viewer));
        $this->assertSame('1.0', Page::loadGamePage('SEEN', $viewer)['release']);
        $this->assertNull(Page::loadGamePage('MUT', $viewer)['base']);
        $this->assertSame([], Sides::sampleUnits(['HID'], viewer: $viewer));
    }

    public function test_an_owner_sees_their_own_hidden_games_and_releases_and_nobody_elses(): void
    {
        $viewer = new Viewer(self::OWNER);

        $this->assertSame(['HID', 'HIDMUT', 'MUT', 'OTHER', 'SEEN'], self::listed($viewer));
        $this->assertSame(['seen' => ['2.0', '1.0'], 'hid' => ['0.1'], 'other' => ['8.0']], Query::fetchReleases($viewer));
        $this->assertSame('0.1', Page::loadGamePage('HID', $viewer)['release']);
        $this->assertSame('2.0', Page::loadGamePage('SEEN', $viewer)['release']);
        $this->assertSame('8.0', Page::loadGamePage('OTHER', $viewer)['release']);
        $this->assertSame([['shortname' => 'HIDMUT', 'title' => 'HIDMUT']], Page::loadGamePage('SEEN', $viewer)['mutators']);
        $this->assertSame(['shortname' => 'HID', 'title' => 'HID'], Page::loadGamePage('MUT', $viewer)['base']);
        $this->assertSame(['HID'], array_keys(Sides::sampleUnits(['HID'], viewer: $viewer)));
    }

    public function test_a_moderator_sees_every_hidden_game_and_release(): void
    {
        $viewer = new Viewer(self::MODERATOR, moderator: true);

        $this->assertSame(['HID', 'HIDMUT', 'MUT', 'OTHER', 'SEEN'], self::listed($viewer));
        $this->assertSame(['seen' => ['2.0', '1.0'], 'other' => ['9.0', '8.0'], 'hid' => ['0.1']], Query::fetchReleases($viewer));
        $this->assertSame('0.1', Page::loadGamePage('HID', $viewer)['release']);
        $this->assertSame('9.0', Page::loadGamePage('OTHER', $viewer)['release']);
        $this->assertSame([['shortname' => 'HIDMUT', 'title' => 'HIDMUT']], Page::loadGamePage('SEEN', $viewer)['mutators']);
        $this->assertSame(['shortname' => 'HID', 'title' => 'HID'], Page::loadGamePage('MUT', $viewer)['base']);
        $this->assertSame(['HID'], array_keys(Sides::sampleUnits(['HID'], viewer: $viewer)));
    }
}
