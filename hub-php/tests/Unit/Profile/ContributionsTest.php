<?php

namespace Tests\Unit\Profile;

use App\Data\Data;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Profile\Contributions;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\SeedsGalleryRows;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** Ported from the Next app's `lib/profile/contributions.test.ts`. */
class ContributionsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGalleryRows;
    use SeedsGameUnitFacts;
    use SeedsMapRows;

    private const ACCOUNT = 'c0000000-0000-0000-0000-000000000001';

    private const OTHER = 'c0000000-0000-0000-0000-000000000002';

    /** The account's profile and a licence row that lets every map be listed. */
    private function seedBase(bool $withProfile = true): void
    {
        if ($withProfile) {
            DB::table('profile')->insert(['user_id' => self::ACCOUNT, 'display_name' => 'Zyx Contributor', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        $this->seedMapLicence();
    }

    private function load(): ?array
    {
        return Contributions::load(Data::anon(), Data::admin(), self::ACCOUNT);
    }

    /** A map id the test can name in a word. */
    private function mapId(string $name): string
    {
        return sprintf('00000000-0000-4000-8000-%012s', bin2hex($name));
    }

    public function test_an_id_that_is_not_a_uuid_is_not_an_account(): void
    {
        $this->assertNull(Contributions::parseAccountId('not-a-uuid'));
        $this->assertNull(Contributions::parseAccountId(''));
        $this->assertNull(Contributions::parseAccountId(self::ACCOUNT.'x'));
        $this->assertNull(Contributions::parseAccountId('c0000000-0000-0000-0000-00000000000g'));
    }

    public function test_a_uuid_is_accepted_and_lower_cased(): void
    {
        $this->assertSame(self::ACCOUNT, Contributions::parseAccountId(strtoupper(self::ACCOUNT)));
    }

    public function test_an_account_with_no_profile_row_has_no_profile_page(): void
    {
        $this->seedBase(withProfile: false);

        $this->assertNull($this->load());
    }

    public function test_an_account_that_has_contributed_nothing_is_a_profile_of_zeros(): void
    {
        $this->seedBase();

        $this->assertSame([
            'name' => 'Zyx Contributor',
            'maps' => ['count' => 0, 'recent' => [], 'pictures' => []],
            'pictures' => ['count' => 0],
            'games' => ['count' => 0, 'recent' => []],
            'items' => ['count' => 0, 'recent' => [], 'cards' => ['pictures' => [], 'shapes' => [], 'counts' => [], 'titles' => [], 'units' => []]],
        ], $this->load());
    }

    public function test_each_kind_of_contribution_is_counted_for_this_account_and_nobody_else(): void
    {
        $this->seedBase();
        $this->seedMap($this->mapId('m1'), 'Zyx One', 'zyx-one', ['owner_user_id' => self::ACCOUNT, 'created_at' => '2026-10-02 10:00:00.000000']);
        $this->seedMap($this->mapId('m2'), 'Zyx Two', 'zyx-two', ['owner_user_id' => self::ACCOUNT, 'created_at' => '2026-10-01 10:00:00.000000']);
        $this->seedMap($this->mapId('m3'), 'Other', 'other', ['owner_user_id' => self::OTHER]);
        foreach (['armsolar', 'armmex', 'armllt'] as $unit) {
            $this->galleryBuildpic('ba', $unit, ['uploaded_by' => self::ACCOUNT]);
        }
        $this->galleryBuildpic('ba', 'armpw', ['uploaded_by' => self::OTHER]);
        $this->insertGame('ZYX', ['display_name' => 'Zyx Game', 'owner_user_id' => self::ACCOUNT]);
        $this->insertGame('OTHER', ['owner_user_id' => self::OTHER]);
        $mine = $this->galleryItem(['title' => 'Zyx item', 'author_id' => self::ACCOUNT, 'created_at' => '2026-11-01 10:00:00.000000']);
        $this->galleryItem(['title' => 'Other item', 'author_id' => self::OTHER]);

        $profile = $this->load();

        $this->assertSame(2, $profile['maps']['count']);
        // Newest first, whatever order they were stored in.
        $this->assertSame(['zyx-one', 'zyx-two'], array_column($profile['maps']['recent'], 'slug'));
        $this->assertSame(['Zyx One', 'Zyx Two'], array_keys($profile['maps']['pictures']));
        $this->assertSame(3, $profile['pictures']['count']);
        $this->assertSame(['count' => 1, 'recent' => [['shortname' => 'ZYX', 'label' => 'Zyx Game', 'logo' => null]]], $profile['games']);
        $this->assertSame(1, $profile['items']['count']);
        $this->assertSame([$mine], array_column($profile['items']['recent'], 'id'));
        $this->assertSame([$mine => ['title' => 'Zyx item', 'tail' => null]], $profile['items']['cards']['titles']);
    }

    public function test_a_game_with_no_display_name_is_listed_by_its_short_name(): void
    {
        $this->seedBase();
        $this->insertGame('ZYX', ['owner_user_id' => self::ACCOUNT]);

        $profile = $this->load();

        $this->assertSame([['shortname' => 'ZYX', 'label' => 'ZYX', 'logo' => null]], $profile['games']['recent']);
    }

    public function test_a_map_the_licence_gate_refuses_is_neither_counted_nor_listed(): void
    {
        $this->seedBase();
        $this->seedMapLicence('Zyx Taken Down', 'denied', 'denied');
        $this->seedMap($this->mapId('m1'), 'Zyx Fine', 'zyx-fine', ['owner_user_id' => self::ACCOUNT]);
        $this->seedMap($this->mapId('m2'), 'Zyx Taken Down', 'zyx-taken-down', ['owner_user_id' => self::ACCOUNT]);

        $profile = $this->load();

        $this->assertSame(1, $profile['maps']['count']);
        $this->assertSame(['zyx-fine'], array_column($profile['maps']['recent'], 'slug'));
    }

    public function test_an_unreadable_licence_gate_fails_the_page_rather_than_listing_every_map(): void
    {
        $this->seedBase();
        $this->failQueriesOn('asset_licence');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('licence gate');
        $this->load();
    }

    public function test_recent_lists_are_newest_first_and_stop_at_their_limit(): void
    {
        $this->seedBase();
        $games = GalleryQuery::PAGE_SIZE + 1;
        for ($i = 1; $i <= $games; $i++) {
            $this->insertGame(sprintf('G%02d', $i), ['owner_user_id' => self::ACCOUNT, 'created_at' => sprintf('2026-10-01T10:%02d:00Z', $i)]);
        }
        $items = [];
        for ($i = 1; $i <= Contributions::RECENT_ITEMS + 1; $i++) {
            $items[$i] = $this->galleryItem(['author_id' => self::ACCOUNT, 'created_at' => sprintf('2026-11-01 10:%02d:00.000000', $i)]);
        }

        $profile = $this->load();

        $this->assertSame(3, Contributions::RECENT_ITEMS);
        $this->assertSame($games, $profile['games']['count']);
        $this->assertCount(GalleryQuery::PAGE_SIZE, $profile['games']['recent']);
        $this->assertSame(sprintf('G%02d', $games), $profile['games']['recent'][0]['shortname']);
        $this->assertSame(Contributions::RECENT_ITEMS + 1, $profile['items']['count']);
        $this->assertSame([$items[4], $items[3], $items[2]], array_column($profile['items']['recent'], 'id'));
    }

    public function test_a_profile_cached_before_profiles_listed_ownership_is_not_served(): void
    {
        $this->seedBase();
        HubCache::remember('profile:'.self::ACCOUNT, [HubCache::ITEMS, HubCache::MAPS, HubCache::GAMES, HubCache::ASSETS], HubCache::HOURS, fn () => ['name' => 'Old', 'items' => ['count' => 1, 'recent' => [['id' => 'i1']]]]);

        $profile = Contributions::cached(self::ACCOUNT);

        $this->assertSame('Zyx Contributor', $profile['name']);
        $this->assertArrayHasKey('cards', $profile['items']);
    }

    public function test_pictures_are_counted_without_fetching_rows(): void
    {
        $this->seedBase();
        $this->galleryBuildpic('ba', 'armsolar', ['uploaded_by' => self::ACCOUNT]);
        $this->galleryBuildpic('ba', 'armmex', ['uploaded_by' => self::ACCOUNT]);
        DB::enableQueryLog();

        $profile = $this->load();

        $own = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'uploaded_by')));
        $this->assertCount(1, $own);
        $this->assertMatchesRegularExpression('/select count\(\*\)/i', $own[0]);
        $this->assertSame(2, $profile['pictures']['count']);
    }
}
