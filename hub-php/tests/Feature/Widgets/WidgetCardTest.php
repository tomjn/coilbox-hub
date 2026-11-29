<?php

namespace Tests\Feature\Widgets;

use App\Domain\Widgets\WidgetEdit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Moderation\ModerationTestCase;

/** A widget page's link preview card (#726). */
class WidgetCardTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const WIDGET = 'eeeeeeee-0000-4000-8000-000000000001';

    private const BACKGROUND = 0x0B0B0D;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hub.games_store' => 'mariadb', 'hub.items_store' => 'mariadb', 'app.url' => 'https://hub.test']);
        Storage::fake('staged');
        $this->supabase();
        DB::table('widget')->insert([
            'id' => self::WIDGET, 'source_url' => 'https://gist.github.com/someone/abc', 'source_key' => hash('sha256', 'abc'),
            'title' => 'Unit stats', 'description' => 'Shows unit stats', 'author' => 'Someone', 'state' => 'listed',
            'created_at' => '2026-11-19 10:00:00.000000', 'updated_at' => '2026-11-20 08:00:00.000000',
        ]);
    }

    public function test_the_page_links_the_widgets_own_card(): void
    {
        $this->get('/widget/'.self::WIDGET)->assertOk()
            ->assertSee('<meta property="og:image" content="https://hub.test/widget/'.self::WIDGET.'/opengraph-image">', false);
    }

    public function test_a_widget_without_an_image_gets_a_card(): void
    {
        $card = $this->card();

        $this->assertSame([1200, 630], [imagesx($card), imagesy($card)]);
        $this->assertSame(self::BACKGROUND, imagecolorat($card, 888, 315));
    }

    public function test_the_card_shows_the_whole_image_at_its_own_proportions(): void
    {
        $this->upload(200, 50);

        $card = $this->card();

        // 480 by 120, against the right padding and centred down the card.
        $this->assertSame(0xFF0000, imagecolorat($card, 1200 - 72 - 475, 315 - 55));
        $this->assertSame(0xFF0000, imagecolorat($card, 1200 - 72 - 5, 315 + 55));
        $this->assertSame(self::BACKGROUND, imagecolorat($card, 888, 315 + 70));
    }

    public function test_a_new_image_and_its_removal_show_in_a_new_card(): void
    {
        $this->assertSame(self::BACKGROUND, imagecolorat($this->card(), 888, 315));

        $this->upload(64, 64);
        $this->assertSame(0xFF0000, imagecolorat($this->card(), 888, 315));

        WidgetEdit::removeImage(self::WIDGET);
        $this->assertSame(self::BACKGROUND, imagecolorat($this->card(), 888, 315));
    }

    public function test_an_edit_to_the_title_author_or_games_shows_in_a_new_card(): void
    {
        DB::table('game')->insert([
            'id' => 'aaaaaaaa-1111-4000-8000-000000000001', 'shortname' => 'byar', 'display_name' => 'Beyond All Reason',
            'links' => '[]', 'conquest_factions' => '[]', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
        ]);
        $seen = [$this->bytes()];
        foreach ([
            ['title' => 'Renamed', 'author' => 'Someone'],
            ['title' => 'Renamed', 'author' => 'Somebody else'],
            ['title' => 'Renamed', 'author' => 'Somebody else', 'games' => ['byar']],
        ] as $edit) {
            $this->assertTrue(WidgetEdit::save(self::WIDGET, $edit)['ok']);
            $seen[] = $this->bytes();
        }

        $this->assertCount(4, array_unique($seen));
    }

    public function test_the_card_is_cached(): void
    {
        $before = $this->bytes();
        // A write that skips WidgetEdit clears nothing.
        DB::table('widget')->where('id', self::WIDGET)->update(['title' => 'Behind the cache']);

        $this->assertSame($before, $this->bytes());
    }

    public function test_a_missing_or_taken_down_widget_has_no_card(): void
    {
        $this->get('/widget/not-a-widget/opengraph-image')->assertNotFound();

        $this->bytes();
        DB::table('widget')->where('id', self::WIDGET)->update(['state' => 'removed']);
        $this->get('/widget/'.self::WIDGET.'/opengraph-image')->assertNotFound();
    }

    private function upload(int $w, int $h): void
    {
        $image = imagecreatetruecolor($w, $h);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagepng($image);
        $file = UploadedFile::fake()->createWithContent('a.png', (string) ob_get_clean());

        $this->assertTrue(WidgetEdit::uploadImage(self::WIDGET, $file)['ok']);
    }

    private function bytes(): string
    {
        return $this->get('/widget/'.self::WIDGET.'/opengraph-image')->assertOk()
            ->assertHeader('Content-Type', 'image/png')->getContent();
    }

    private function card(): \GdImage
    {
        return imagecreatefromstring($this->bytes());
    }
}
