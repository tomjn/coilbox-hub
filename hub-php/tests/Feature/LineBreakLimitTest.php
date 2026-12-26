<?php

namespace Tests\Feature;

use App\Domain\Account\Caller;
use App\Domain\Engines\Engines;
use App\Domain\Gallery\ItemWrites;
use App\Domain\Games\GameEdits;
use App\Domain\Games\GameFacts;
use App\Domain\Maps\Js;
use App\Domain\Maps\MapEdits;
use App\Domain\Maps\MapSubmit;
use App\Domain\Maps\Report;
use App\Domain\Mirrors\MirrorRequests;
use App\Domain\Mirrors\UploadFacts;
use App\Domain\Moderation\Reports;
use App\Domain\Replays\LobbyServerEdit;
use App\Domain\Replays\LobbyServerOwnership;
use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\ReplayModeration;
use App\Domain\Skins\SkinModeration;
use App\Domain\Skins\SkinOwnership;
use App\Domain\Widgets\WidgetAdd;
use App\Domain\Widgets\WidgetOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGalleryRows;
use Tests\Concerns\SeedsMapRows;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * A browser sends a line break as `\r\n` and counts it as one character, so
 * text that fills its box is counted, cut and saved with `\n` (#1086).
 */
class LineBreakLimitTest extends ModerationTestCase
{
    use RefreshDatabase, SeedsGalleryRows, SeedsMapRows;

    private const GAME = 'aaaaaaaa-1111-4000-8000-000000000001';

    private const AT = '2026-10-01 10:00:00.000000';

    /** Text the browser counts as `$length` characters, as it sends it. */
    private static function typed(int $length): string
    {
        $pairs = intdiv($length - 1, 2);

        return str_repeat("a\r\n", $pairs).str_repeat('z', $length - 2 * $pairs);
    }

    private static function counted(int $length): string
    {
        return str_replace("\r\n", "\n", self::typed($length));
    }

    private function account(): Caller
    {
        $this->grantCapability();
        DB::table('profile')->updateOrInsert(['user_id' => self::MODERATOR], ['display_name' => 'Moddy', 'created_at' => self::AT, 'updated_at' => self::AT]);

        return Caller::account(self::MODERATOR, 'aal1');
    }

    private function game(?string $owner): void
    {
        DB::table('game')->insert(['id' => self::GAME, 'shortname' => 'byar', 'display_name' => 'Beyond All Reason', 'owner_user_id' => $owner, 'links' => '[]', 'conquest_factions' => '[]', 'created_at' => self::AT, 'updated_at' => self::AT]);
    }

    private function server(): int
    {
        $this->assertNull(LobbyServers::create('A server', 'lobby.example.org', 8200, self::MODERATOR));

        return (int) DB::table('lobby_server')->value('id');
    }

    private function widget(): string
    {
        DB::table('widget')->insert(['id' => 'cccccccc-0000-4000-8000-00000000000c', 'source_url' => 'https://example.org/a.lua', 'title' => 'A widget', 'author' => 'Someone', 'state' => 'listed', 'created_at' => self::AT, 'updated_at' => self::AT]);

        return 'cccccccc-0000-4000-8000-00000000000c';
    }

    private function skin(): string
    {
        DB::table('skin')->insert(['id' => 'dddddddd-0000-4000-8000-00000000000d', 'source_repo' => 'a/b', 'source_key' => hash('sha256', 'a/b'), 'title' => 'A skin', 'author' => 'a', 'state' => 'listed', 'created_at' => self::AT, 'updated_at' => self::AT]);

        return 'dddddddd-0000-4000-8000-00000000000d';
    }

    public function test_an_item_description_at_its_limit_is_published_and_edited(): void
    {
        $this->account();
        $published = ItemWrites::publish(self::MODERATOR, [
            'kind' => 'preset', 'kind_version' => 1, 'title' => 'An item', 'description' => self::typed(2000), 'game_name' => null,
            'game_key' => null, 'map_name' => null, 'tags' => [], 'container' => ['payload' => new \stdClass],
        ]);
        $this->assertSame(self::counted(2000), DB::table('item')->where('id', $published['id'])->value('description'));

        $id = $this->galleryItem(['author_id' => self::MODERATOR]);
        ItemWrites::update($id, self::MODERATOR, false, ['description' => self::typed(2000)]);
        $this->assertSame(self::counted(2000), DB::table('item')->where('id', $id)->value('description'));
    }

    public function test_a_widget_description_at_its_limit_is_accepted(): void
    {
        $details = WidgetAdd::details(['title' => 'A widget', 'author' => 'Someone', 'description' => self::typed(WidgetAdd::MAX['description'])]);

        $this->assertSame(self::counted(WidgetAdd::MAX['description']), $details['values']['description'] ?? $details['message']);
    }

    public function test_a_lobby_server_description_at_its_limit_is_saved(): void
    {
        $this->account();
        $id = $this->server();

        $answer = LobbyServerEdit::saveBranding($id, ['label' => 'A server', 'description' => self::typed(LobbyServerEdit::DESCRIPTION_MAX)]);

        $this->assertTrue($answer['ok'], $answer['message']);
        $this->assertSame(self::counted(LobbyServerEdit::DESCRIPTION_MAX), DB::table('lobby_server')->value('description'));
    }

    public function test_a_mirror_rejection_reason_at_its_limit_is_saved(): void
    {
        $this->account();
        DB::table('mirror_request')->insert([
            'public_key' => 'key', 'mirror_id' => 'attic', 'name' => 'Attic', 'base_url' => 'https://mirror.example.org',
            'requested_by' => self::MODERATOR, 'requested_at' => self::AT, 'checked_at' => self::AT, 'state' => 'waiting',
        ]);

        MirrorRequests::reject(self::MODERATOR, 'key', self::typed(MirrorRequests::REASON_MAX));

        $this->assertSame(self::counted(MirrorRequests::REASON_MAX), DB::table('mirror_request')->value('rejection_reason'));
    }

    public function test_a_game_description_and_unit_snippet_at_their_limits_are_kept_whole(): void
    {
        $caller = $this->account();
        $this->game(self::MODERATOR);
        DB::table('game_unit')->insert(['game_id' => self::GAME, 'unit_name' => 'armcom', 'full_name' => 'Arm Commander', 'build_options' => '[]', 'stats' => '{}', 'facts_digest' => '', 'morph_targets' => '[]', 'last_seen_at' => self::AT, 'created_at' => self::AT, 'updated_at' => self::AT]);

        GameEdits::editGameDetails($caller, self::MODERATOR, 'byar', 'Beyond All Reason', self::typed(4000), [], []);
        GameEdits::setSnippet($caller, self::MODERATOR, 'byar', 'armcom', self::typed(2000));

        $this->assertSame(self::counted(4000), DB::table('game')->value('description'));
        $this->assertSame(self::counted(2000), DB::table('game_unit')->value('snippet'));
    }

    public function test_ownership_notes_at_their_limit_are_kept_whole(): void
    {
        $caller = $this->account();
        $this->game(null);
        $this->seedMap('eeeeeeee-0000-4000-8000-00000000000e', 'Comet Catcher', 'comet-catcher');
        $note = self::typed(2000);

        GameEdits::requestOwnership($caller, self::MODERATOR, 'byar', $note);
        MapEdits::requestOwnership($caller, self::MODERATOR, 'comet-catcher', 'map', $note);
        WidgetOwnership::request(self::MODERATOR, $this->widget(), $note);
        SkinOwnership::request(self::MODERATOR, $this->skin(), $note);
        LobbyServerOwnership::request(self::MODERATOR, $this->server(), $note);

        foreach (['game', 'map', 'widget', 'skin', 'lobby_server'] as $kind) {
            $this->assertSame(self::counted(2000), DB::table($kind.'_ownership_request')->value('note'), $kind);
        }
    }

    public function test_report_reasons_at_their_limit_are_kept_whole(): void
    {
        $this->account();
        $this->seedMap('eeeeeeee-0000-4000-8000-00000000000e', 'Comet Catcher', 'comet-catcher');
        DB::table('replay')->insert(['game_id' => 'abc', 'state' => 'listed', 'uploader' => self::MODERATOR, 'sha256' => str_repeat('ab', 32), 'size' => 1, 'summary' => '{}', 'upload_mirror_id' => 'm', 'upload_id' => 'u', 'received_at' => self::AT, 'created_at' => self::AT, 'updated_at' => self::AT]);
        $item = $this->galleryItem();
        $reason = self::typed(Reports::MAX_REASON);

        $this->signedIn()->post('/item/'.$item.'/report', ['reason' => $reason]);
        Report::file(null, 'eeeeeeee-0000-4000-8000-00000000000e', 'other', $reason);
        ReplayModeration::report(self::MODERATOR, 'abc', $reason);
        SkinModeration::report(self::MODERATOR, $this->skin(), $reason);

        foreach (['item_id', 'map_id', 'replay_id', 'skin_id'] as $column) {
            $this->assertSame(self::counted(Reports::MAX_REASON), DB::table('report')->whereNotNull($column)->value('reason'), $column);
        }
    }

    public function test_upload_facts_at_their_limits_are_accepted(): void
    {
        $map = UploadFacts::parse([
            'sha256' => str_repeat('ab', 32), 'size' => 1, 'kind' => 'map', 'filename' => 'comet.sd7', 'internal_name' => 'Comet',
            'version' => '1', 'description' => self::typed(4000),
        ]);
        $engine = UploadFacts::parse([
            'sha256' => str_repeat('ab', 32), 'size' => 1, 'kind' => 'engine', 'filename' => 'recoil_2025.04.01_amd64-linux.7z',
            'version' => '2025.04.01', 'platform' => 'amd64-linux', 'note' => self::typed(Engines::NOTE_MAX),
        ]);

        $this->assertSame(self::counted(4000), $map['description'] ?? $map);
        $this->assertSame(self::counted(Engines::NOTE_MAX), $engine['description'] ?? $engine);
    }

    public function test_game_and_map_facts_descriptions_at_their_limit_are_accepted(): void
    {
        $facts = GameFacts::parse(json_decode(json_encode([
            'format' => GameFacts::FORMAT, 'version' => GameFacts::VERSION, 'shortname' => 'byar', 'release' => '1',
            'units' => [['name' => 'armcom']], 'description' => self::typed(4000),
        ])));
        Js::parse(json_encode(['format' => MapSubmit::FORMAT, 'version' => MapSubmit::VERSION, 'maps' => [[
            'map_name' => 'Comet', 'description' => self::typed(4000), 'source_archive' => 'Comet', 'source_hash' => 'h',
            'catalog_version' => 1, 'width_elmos' => 512, 'height_elmos' => 512, 'world_height_min' => 0, 'world_height_max' => 1,
        ]]]), $body);
        $maps = MapSubmit::parse($body);

        $this->assertStringContainsString(json_encode(self::counted(4000)), json_encode($facts));
        $this->assertStringContainsString(json_encode(self::counted(4000)), json_encode($maps));
    }
}
