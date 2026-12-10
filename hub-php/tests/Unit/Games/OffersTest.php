<?php

namespace Tests\Unit\Games;

use App\Domain\Games\Offers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\TestCase;

/**
 * `lib/games/offers.test.ts` only covers `decideDownloadOffer`, which writes
 * and is ported with the editing pages. These cover the queue read.
 */
class OffersTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameUnitFacts;

    private function offer(string $shortname, array $over = []): void
    {
        DB::table('game_download_offer')->insert($over + [
            'game_id' => $this->gameId($shortname), 'kind' => 'rapid', 'value' => 'ba:stable', 'asset' => null, 'filename' => null,
            'offered_by' => '11111111-1111-1111-1111-111111111111', 'state' => 'held', 'created_at' => '2026-01-01 00:00:00.000000',
        ]);
    }

    public function test_the_queue_is_the_held_offers_oldest_first_with_the_games_shortname(): void
    {
        $this->insertGame('BA');
        $this->insertGame('ZK');
        $this->offer('ZK', ['kind' => 'github', 'value' => 'a/b', 'asset' => 'b', 'filename' => 'b.sdz', 'created_at' => '2026-01-02 00:00:00.000000']);
        $this->offer('BA');
        $this->offer('BA', ['state' => 'accepted', 'created_at' => '2026-01-03 00:00:00.000000']);

        $offers = array_map(fn (array $offer) => array_replace($offer, ['created_at' => $offer['created_at']->toIso8601String()]), Offers::fetchDownloadOffers());

        $this->assertSame([
            ['id' => 2, 'shortname' => 'BA', 'kind' => 'rapid', 'value' => 'ba:stable', 'asset' => null, 'filename' => null, 'created_at' => '2026-01-01T00:00:00+00:00'],
            ['id' => 1, 'shortname' => 'ZK', 'kind' => 'github', 'value' => 'a/b', 'asset' => 'b', 'filename' => 'b.sdz', 'created_at' => '2026-01-02T00:00:00+00:00'],
        ], $offers);
    }

    public function test_a_game_id_narrows_the_queue_to_that_game(): void
    {
        $this->insertGame('BA');
        $this->insertGame('ZK');
        $this->offer('BA');
        $this->offer('ZK');

        $offers = Offers::fetchDownloadOffers($this->gameId('ZK'));

        $this->assertSame(['ZK'], array_column($offers, 'shortname'));
    }

    public function test_an_unreadable_queue_is_empty_rather_than_an_error(): void
    {
        $this->assertSame([], $this->withBrokenDatabase(fn () => Offers::fetchDownloadOffers()));
    }
}
