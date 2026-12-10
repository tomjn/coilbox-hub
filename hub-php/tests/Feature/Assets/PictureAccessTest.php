<?php

namespace Tests\Feature\Assets;

use App\Domain\Account\Caller;
use App\Domain\Assets\AssetResolver;
use App\Domain\Assets\AssetRows;
use App\Domain\Assets\AssetWrites;
use App\Domain\Assets\ModeratorRequired;
use App\Domain\Assets\PictureModeration;
use App\Domain\Assets\PictureTakeoverRefused;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * Who may call each picture function (#992). The moderator ones check the
 * session they are given. The ones the promotion job and the allowances page
 * use are reached only through the job's token or a moderator's page.
 */
class PictureAccessTest extends ModerationTestCase
{
    private const UPLOADER = '11111111-1111-1111-1111-111111111111';

    private const STRANGER = '22222222-2222-2222-2222-222222222222';

    private const ASSET = 'aaaaaaaa-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        config(['hub.promotion.token_hash' => hash('sha256', 'cbpj_test-token'), 'hub.promotion.next_token_hash' => '']);
    }

    /** @param array<string, mixed> $over */
    private function asset(array $over = []): void
    {
        DB::table('asset')->insert([
            'id' => self::ASSET, 'game' => 'BYAR', 'unit_name' => 'armsolar', 'map_name' => null, 'variant' => 'buildpic',
            'source_hash' => 'raw-abc', 'hash' => str_repeat('a', 64), 'encode_profile' => 'webp-lossless-256',
            'path' => 'units/BYAR/buildpic/'.str_repeat('a', 64).'.webp', 'origin' => 'extracted', 'tier' => 'bucket',
            'mime' => 'image/webp', 'bytes' => 40, 'width' => 128, 'height' => 128, 'source_archive' => 'byar_1.2.sdz',
            'seen_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'uploaded_by' => self::UPLOADER, 'moderation' => 'pending',
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'), ...$over,
        ]);
    }

    /**
     * Every row of the picture tables.
     *
     * @return array<string, list<object>>
     */
    private function pictureRows(): array
    {
        $rows = [];
        foreach (['asset', 'asset_event', 'asset_upload_ip', 'asset_source_conflict', 'asset_withdrawal', 'staged_object_deletion'] as $table) {
            $rows[$table] = DB::table($table)->get()->all();
        }

        return $rows;
    }

    /** @return array<string, Caller> */
    private function nonModerators(): array
    {
        $this->hubToken(self::STRANGER);

        return [
            'signed out' => Caller::nobody(),
            'signed in without can_moderate' => Caller::account(self::STRANGER, 'aal1'),
            'the hub itself' => Caller::server(),
        ];
    }

    public function test_each_moderator_function_refuses_somebody_who_may_not_moderate(): void
    {
        $this->asset(['moderation' => 'approved', 'approval_source' => 'moderator']);
        DB::table('asset_source_conflict')->insert([
            'id' => 7, 'asset_id' => self::ASSET, 'source_archive' => 'byar_1.3.sdz', 'held_source_hash' => 'raw-abc',
            'reported_source_hash' => 'raw-def', 'reported_by' => self::UPLOADER, 'at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $calls = [
            'approve' => fn (Caller $c) => PictureModeration::approve($c, [self::ASSET]),
            'reject' => fn (Caller $c) => PictureModeration::reject($c, self::ASSET, 'safety'),
            'return' => fn (Caller $c) => PictureModeration::return($c, self::ASSET),
            'approvedSourceConflicts' => fn (Caller $c) => PictureModeration::approvedSourceConflicts($c, 10),
            'acknowledgeSourceConflict' => fn (Caller $c) => PictureModeration::acknowledgeSourceConflict($c, 7),
        ];
        $clients = $this->nonModerators();
        $before = $this->rowCounts();
        $asset = DB::table('asset')->find(self::ASSET);

        foreach ($clients as $who => $client) {
            foreach ($calls as $name => $call) {
                try {
                    $call($client);
                    $this->fail($name.' let '.$who.' through');
                } catch (ModeratorRequired) {
                    // Refused.
                }
            }
        }

        $this->assertEquals($asset, DB::table('asset')->find(self::ASSET));
        $this->assertNull(DB::table('asset_source_conflict')->value('acknowledged_at'));
        $this->assertSame(0, DB::table('asset_event')->count());
        $this->assertSame($before, $this->rowCounts());
    }

    public function test_a_moderator_may_only_reject_as_safety_or_editorial(): void
    {
        $this->grantCapability();
        $this->asset();

        $this->expectException(InvalidArgumentException::class);
        PictureModeration::reject(Caller::account(self::MODERATOR, 'aal1'), self::ASSET, 'unrecorded');
    }

    public function test_the_job_functions_answer_only_the_job_token(): void
    {
        $this->grantCapability();
        $this->asset(['moderation' => 'approved', 'approval_source' => 'moderator']);
        DB::table('asset_withdrawal')->insert(['asset_id' => self::ASSET, 'path' => 'p', 'at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        $before = $this->pictureRows();

        $routes = [
            ['POST', 'promote', ['ids' => [self::ASSET], 'paths' => ['units/x.webp']]],
            ['POST', 'withdrawals/settle', ['ids' => [self::ASSET]]],
            ['POST', 'pending-deletions/clear', ['ids' => [self::ASSET]]],
            ['POST', 'staged/reserve', ['paths' => ['units/orphan.webp'], 'queued_is_claimed' => true]],
            ['POST', 'staged/release', ['paths' => ['units/orphan.webp']]],
            ['GET', 'staged/unclaimed', []],
            ['GET', 'meters', []],
        ];
        foreach ($routes as [$method, $path, $body]) {
            // A moderator's session is not the job's token.
            $this->signedIn()->json($method, '/api/v1/promotion/'.$path, $body)->assertStatus(401);
        }

        $this->assertEquals($before, $this->pictureRows());
    }

    public function test_the_allowances_page_is_for_moderators_only(): void
    {
        $this->hubToken(self::MODERATOR);

        $this->signedIn()->get('/ops')->assertNotFound();
        $this->get('/ops')->assertNotFound();
    }

    public function test_a_picture_goes_to_another_account_only_if_that_account_may_replace_any(): void
    {
        $this->asset();

        try {
            AssetWrites::change(fn (Builder $q) => $q->where('id', self::ASSET), ['uploaded_by' => self::STRANGER], null);
            $this->fail('the picture changed hands');
        } catch (PictureTakeoverRefused) {
            // Refused.
        }
        $this->assertSame(self::UPLOADER, DB::table('asset')->value('uploaded_by'));

        $this->grantCapability('can_replace_any_asset', self::STRANGER);
        $this->assertSame(1, AssetWrites::change(fn (Builder $q) => $q->where('id', self::ASSET), ['uploaded_by' => self::STRANGER], null));
        $this->assertSame(['replaced', self::STRANGER, self::UPLOADER], array_values((array) DB::table('asset_event')->first(['action', 'actor', 'uploader'])));
    }

    public function test_a_map_name_full_of_punctuation_finds_only_its_own_picture(): void
    {
        $name = 'a,b.c(d):e"f\\g\'h';
        $map = fn (string $id, string $mapName) => [
            'id' => $id, 'game' => null, 'unit_name' => null, 'map_name' => $mapName, 'variant' => 'minimap', 'map_width' => 8, 'map_height' => 8,
            'path' => 'maps/'.$id.'.webp', 'moderation' => 'approved', 'approval_source' => 'seed',
        ];
        $this->asset($map(self::ASSET, $name));
        $this->asset($map('aaaaaaaa-0000-4000-8000-000000000002', 'a'));

        $found = AssetRows::whereIdentities(DB::table('asset'), [AssetResolver::map($name)])->pluck('id')->all();

        $this->assertSame([self::ASSET], $found);
    }
}
