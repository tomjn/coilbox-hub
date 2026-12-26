<?php

namespace Tests\Feature\Games;

use App\Domain\Games\GameFacts;
use App\Domain\Games\Submit;
use App\Domain\Moderation\Queue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;
use Tests\Unit\Assets\ImageAndCapsTest;

/**
 * Map icons (#896): icon types and each unit's icon type on the facts route,
 * an icon type's picture on the asset routes, and the replay page's read of
 * a game's icons. `docs/unit-icons.md` is the contract.
 */
class UnitIconsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hub.asset_cdn_base' => null, 'app.url' => 'https://hub.test']);
        Storage::fake('staged');
        $this->seedCatalogue();
    }

    private function submit(array $body, string $user = self::OWNER): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->hubToken($user))
            ->postJson('/api/v1/games/facts', $body + ['format' => GameFacts::FORMAT, 'version' => 1]);
    }

    /** @return array<string, float> */
    private function iconTypes(): array
    {
        return DB::table('game_icon_type')->where('game_id', self::GAME)->orderBy('name')->pluck('size', 'name')->map(fn ($size) => (float) $size)->all();
    }

    private function unitIcon(string $unit): ?string
    {
        return DB::table('game_unit')->where('game_id', self::GAME)->where('unit_name', $unit)->value('icon_type');
    }

    private function upload(array $over = [], string $user = self::OWNER): TestResponse
    {
        $bytes = ImageAndCapsTest::webp(128, 128, true);
        $declaration = json_encode([
            'keyed_on' => 'icon', 'game' => 'BA', 'icon_type' => 'commander', 'variant' => 'icon',
            'source_hash' => 'raw-icon', 'encode_profile' => 'webp-lossless-128', 'origin' => 'extracted',
            'mime' => 'image/webp', 'bytes' => strlen($bytes), 'source_archive' => 'ba_3.0.sdz', ...$over,
        ]);

        return $this->withHeader('Authorization', 'Bearer '.$this->hubToken($user))
            ->post('/api/v1/assets/upload', ['asset' => $declaration, 'file' => UploadedFile::fake()->createWithContent('icon.webp', $bytes)]);
    }

    /** @param array<string, mixed> $over */
    private function iconRow(string $iconType, array $over = []): void
    {
        DB::table('asset')->insert([
            'id' => (string) Str::uuid(), 'game' => 'BA', 'unit_name' => null, 'map_name' => null, 'faction_key' => null,
            'icon_type' => $iconType, 'variant' => 'icon', 'source_hash' => 'raw', 'hash' => 'h'.$iconType,
            'encode_profile' => 'webp-lossless-128', 'path' => 'units/BA/icon/h'.$iconType.'.webp', 'origin' => 'extracted',
            'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 128, 'height' => 128, 'map_width' => null,
            'map_height' => null, 'source_archive' => 'ba_3.0.sdz', 'seen_at' => '2026-09-01 10:00:00.000000', 'promoted_at' => null,
            'uploaded_by' => self::OWNER, 'moderation' => 'approved', 'approval_source' => 'bypass',
            'created_at' => '2026-09-01 10:00:00.000000', 'updated_at' => '2026-09-01 10:00:00.000000', ...$over,
        ]);
    }

    public function test_facts_with_icon_types_store_them_and_each_units_icon_type(): void
    {
        $response = $this->submit([
            'shortname' => 'BA', 'release' => '3.0',
            'iconTypes' => [['name' => 'commander', 'size' => 1.5], ['name' => 'energy', 'size' => 1]],
            'units' => [
                ['name' => 'armcom', 'fullName' => 'Arm Commander', 'iconType' => 'commander'],
                ['name' => 'armsolar', 'fullName' => 'Solar Collector', 'iconType' => ' energy '],
            ],
        ]);

        // Icon types get no answers of their own, so the results keep their shape.
        $response->assertOk()->assertJsonPath('results', [
            ['kind' => 'unit', 'name' => 'armcom', 'outcome' => 'accepted'],
            ['kind' => 'unit', 'name' => 'armsolar', 'outcome' => 'accepted'],
        ]);
        $this->assertSame(['commander' => 1.5, 'energy' => 1.0], $this->iconTypes());
        $this->assertSame('commander', $this->unitIcon('armcom'));
        $this->assertSame('energy', $this->unitIcon('armsolar'));
        $this->assertNull($this->unitIcon('corcom'));
    }

    public function test_facts_without_icon_types_store_none_and_keep_what_is_held(): void
    {
        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [['name' => 'armcom', 'fullName' => 'Arm Commander']]])
            ->assertOk()->assertJsonPath('results.0.outcome', 'accepted');
        $this->assertSame([], $this->iconTypes());
        $this->assertNull($this->unitIcon('armcom'));

        $this->submit([
            'shortname' => 'BA', 'release' => '3.1', 'iconTypes' => [['name' => 'commander', 'size' => 2]],
            'units' => [['name' => 'armcom', 'fullName' => 'Arm Commander', 'iconType' => 'commander']],
        ])->assertOk();

        // An older Coilbox sends neither field, and the hub keeps both.
        $this->submit(['shortname' => 'BA', 'release' => '3.2', 'units' => [['name' => 'armcom', 'fullName' => 'Arm Commander']]])->assertOk();
        $this->assertSame(['commander' => 2.0], $this->iconTypes());
        $this->assertSame('commander', $this->unitIcon('armcom'));
    }

    public function test_a_list_of_icon_types_replaces_the_held_one(): void
    {
        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [], 'iconTypes' => [['name' => 'a', 'size' => 1], ['name' => 'b', 'size' => 1]]])->assertOk();
        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [], 'iconTypes' => [['name' => 'b', 'size' => 3], ['name' => 'c', 'size' => 0.5]]])->assertOk();
        $this->assertSame(['b' => 3.0, 'c' => 0.5], $this->iconTypes());

        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [], 'iconTypes' => []])->assertOk();
        $this->assertSame([], $this->iconTypes());
    }

    public function test_a_unit_without_an_icon_type_digests_as_it_did_before_icons(): void
    {
        $unit = ['name' => 'armcom', 'full_name' => 'Arm Commander', 'faction_key' => 'arm', 'build_options' => [], 'stats' => [], 'morph_targets' => []];

        $this->assertSame(Submit::unitDigest($unit), Submit::unitDigest([...$unit, 'icon_type' => null]));
        $this->assertNotSame(Submit::unitDigest($unit), Submit::unitDigest([...$unit, 'icon_type' => 'commander']));
    }

    public function test_a_known_unit_that_gains_an_icon_type_is_accepted(): void
    {
        $unit = ['name' => 'armcom', 'fullName' => 'Arm Commander'];
        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [$unit]])->assertJsonPath('results.0.outcome', 'accepted');
        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [$unit]])->assertJsonPath('results.0.outcome', 'unchanged');
        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [[...$unit, 'iconType' => 'commander']]])->assertJsonPath('results.0.outcome', 'accepted');

        $this->assertSame('commander', $this->unitIcon('armcom'));
    }

    public function test_icon_fields_that_break_the_rules_refuse_the_request(): void
    {
        $base = ['shortname' => 'BA', 'release' => '3.0', 'units' => []];
        $cases = [
            'An icon type has an unknown field: scale' => ['iconTypes' => [['name' => 'a', 'size' => 1, 'scale' => 2]]],
            'The icon type "a" needs a `size` that is a number.' => ['iconTypes' => [['name' => 'a', 'size' => '1']]],
            'The icon type "a" is sent twice.' => ['iconTypes' => [['name' => 'a', 'size' => 1], ['name' => ' a', 'size' => 2]]],
            'An icon type `name` is required and must be a string of 1 to 128 characters.' => ['iconTypes' => [['name' => str_repeat('x', 129), 'size' => 1]]],
            '`iconTypes` must be an array of {name, size} objects.' => ['iconTypes' => ['a' => ['name' => 'a', 'size' => 1]]],
            'A unit `iconType` must be a string of at most 128 characters.' => ['units' => [['name' => 'armcom', 'iconType' => 3]]],
        ];
        foreach ($cases as $error => $over) {
            $this->submit([...$base, ...$over])->assertStatus(400)->assertExactJson(['error' => $error]);
        }
        $this->assertSame([], $this->iconTypes());
    }

    public function test_an_icon_picture_uploads_once_its_icon_type_is_listed(): void
    {
        $this->upload()->assertStatus(404)
            ->assertExactJson(['error' => 'The game "BA" has no icon type named "commander". Send its facts first.']);
        $this->assertSame(0, DB::table('asset')->count());

        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [], 'iconTypes' => [['name' => 'commander', 'size' => 1]]])->assertOk();

        // The game's owner skips the queue, as for its unit pictures.
        $this->upload()->assertStatus(201)->assertJson(['moderation' => 'approved']);

        $hash = hash('sha256', ImageAndCapsTest::webp(128, 128, true));
        $row = DB::table('asset')->sole();
        $this->assertSame(
            ['BA', 'commander', 'icon', null, null, null, 'units/BA/icon/'.$hash.'.webp', 'approved'],
            [$row->game, $row->icon_type, $row->variant, $row->unit_name, $row->faction_key, $row->map_name, $row->path, $row->moderation],
        );
        $this->assertSame(['name' => 'commander', 'detail' => 'BA icon'], Queue::caption((array) $row));

        // Somebody else cannot replace it, and the have check reports it as held.
        $this->upload(['icon_type' => 'commander', 'source_hash' => 'raw-other'], self::STRANGER)->assertStatus(409);
        $this->withHeader('Authorization', 'Bearer '.$this->hubToken(self::STRANGER))
            ->postJson('/api/v1/assets/have', ['keys' => [['keyed_on' => 'icon', 'game' => 'BA', 'icon_type' => 'commander', 'variant' => 'icon', 'source_hash' => 'raw-icon']]])
            ->assertOk()
            ->assertJsonPath('results', [['keyed_on' => 'icon', 'game' => 'BA', 'icon_type' => 'commander', 'variant' => 'icon', 'status' => 'have']]);
    }

    public function test_a_strangers_icon_picture_waits_for_a_moderator(): void
    {
        $this->submit(['shortname' => 'BA', 'release' => '3.0', 'units' => [], 'iconTypes' => [['name' => 'commander', 'size' => 1]]])->assertOk();

        $this->upload([], self::STRANGER)->assertStatus(201)->assertJson(['moderation' => 'pending']);
    }

    public function test_an_icon_declaration_must_be_an_icon(): void
    {
        $this->upload(['variant' => 'buildpic'])->assertStatus(400)->assertExactJson(['error' => '`variant` on an icon must be "icon".']);
        $this->upload(['unit_name' => 'armcom'])->assertStatus(400)->assertExactJson(['error' => 'Unknown field: unit_name']);
    }

    public function test_the_icons_route_gives_the_types_their_approved_pictures_and_the_units(): void
    {
        $this->submit([
            'shortname' => 'BA', 'release' => '3.0',
            'iconTypes' => [['name' => 'energy', 'size' => 1], ['name' => 'commander', 'size' => 1.5], ['name' => 'waiting', 'size' => 1]],
            'units' => [
                ['name' => 'armcom', 'fullName' => 'Arm Commander', 'iconType' => 'commander'],
                ['name' => 'armsolar', 'fullName' => 'Solar Collector', 'iconType' => 'energy'],
            ],
        ])->assertOk();
        $this->iconRow('commander');
        $this->iconRow('energy', ['tier' => 'bucket', 'bytes_missing_at' => '2026-09-02 10:00:00.000000']);
        $this->iconRow('waiting', ['moderation' => 'pending', 'approval_source' => null]);

        $this->getJson('/api/v1/games/BA/icons')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=60, public, s-maxage=60')
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertExactJson([
                'format' => 'coilbox-hub-game-icons',
                'version' => 1,
                'shortname' => 'BA',
                'icon_types' => [
                    ['name' => 'commander', 'size' => 1.5, 'picture' => ['url' => 'https://tomjn.github.io/coilbox-assets/units/BA/icon/hcommander.webp', 'width' => 128, 'height' => 128]],
                    ['name' => 'energy', 'size' => 1, 'picture' => null],
                    ['name' => 'waiting', 'size' => 1, 'picture' => null],
                ],
                'units' => ['armcom' => 'commander', 'armsolar' => 'energy'],
            ]);
    }

    public function test_the_icons_route_answers_an_empty_game_and_refuses_an_unknown_or_hidden_one(): void
    {
        $this->getJson('/api/v1/games/BA/icons')->assertOk()->assertJsonPath('icon_types', [])->assertSee('"units":{}', false);
        $this->getJson('/api/v1/games/NOPE/icons')->assertStatus(404)->assertExactJson(['error' => 'No such game.']);
        $this->getJson('/api/v1/games/HID/icons')->assertStatus(404);
    }
}
