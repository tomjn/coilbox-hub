<?php

namespace Tests\Feature\Mirrors;

use App\Data\Data;
use App\Data\DataException;
use App\Domain\Mirrors\ArchivePages;
use App\Domain\Mirrors\Mismatch;
use App\Domain\Mirrors\Registry;
use App\Domain\Mirrors\Removal;
use App\Domain\Mirrors\Uploads;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Moderation\ModerationTestCase;
use Tests\Unit\Mirrors\MirrorFixtures;

/**
 * Who may call each mirror and archive method (#993). Each refuses a caller
 * who may not, and writes nothing. The mirror report, upload and catalogue
 * methods have no caller to check. Only their routes reach them, and the API
 * tests in this folder check those routes refuse a bad signature or token.
 */
class MirrorAccessTest extends ModerationTestCase
{
    use MirrorFixtures;

    private const UPLOADER = '11111111-1111-1111-1111-111111111111';

    private const STRANGER = '22222222-2222-2222-2222-222222222222';

    private const MAP = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const ARCHIVE = 'dddddddd-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantCapability();
        DB::table('mirror')->insert([
            'id' => 'jj-darkstars', 'name' => 'jj.darkstars.co.uk', 'base_url' => 'https://mirror.test',
            'public_key' => self::fixtureKeys()['mirror_public_key'], 'enabled' => true, 'healthy' => true,
            'created_at' => '2026-11-17 12:00:00.000000',
        ]);
        DB::table('map')->insert([
            'id' => self::MAP, 'map_name' => 'Comet Catcher 1.8', 'slug' => 'comet-catcher', 'width_elmos' => 6144, 'height_elmos' => 6144,
            'world_height_min' => -10.0, 'world_height_max' => 300.0, 'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h',
            'source_archive' => 'Comet Catcher 1.8', 'catalog_version' => 1, 'facts_digest' => 'd', 'owner_user_id' => self::UPLOADER,
            'seen_at' => '2026-10-01 10:00:00.000000', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
        ]);
        DB::table('archive')->insert([
            'id' => self::ARCHIVE, 'sha256' => str_repeat('a', 64), 'filename' => 'Comet Catcher 1.8.sd7', 'filename_lower' => 'comet catcher 1.8.sd7',
            'kind' => 'map', 'internal_name' => 'Comet Catcher 1.8', 'version' => '', 'shortname' => null, 'author' => 'Beherith',
            'description' => null, 'size' => 43, 'uploader' => self::UPLOADER, 'state' => 'listed', 'game_id' => null,
            'upload_mirror_id' => 'jj-darkstars', 'reserved_until' => '2099-01-01 00:00:00.000000', 'listed_at' => '2026-11-18 10:00:00.000000',
            'created_at' => '2026-11-18 09:00:00.000000', 'updated_at' => '2026-11-18 10:00:00.000000',
        ]);
        DB::table('archive_mismatch')->insert([
            'archive_id' => self::ARCHIVE, 'found' => '{"version":"2"}', 'ip' => '203.0.113.5', 'created_at' => '2026-11-18 11:00:00.000000',
        ]);
    }

    /** Every caller but a moderator: nobody, the uploader, a stranger and a moderator who has not entered their code. */
    private function notModerators(): array
    {
        $this->requireSecondFactor();

        return [
            'nobody' => null,
            'uploader' => Data::forUser(self::UPLOADER, 'aal1'),
            'stranger' => Data::forUser(self::STRANGER, 'aal1'),
            'moderator without their code' => Data::forUser(self::MODERATOR, 'aal1'),
        ];
    }

    public function test_only_a_moderator_lists_adds_removes_or_switches_on_mirrors(): void
    {
        $callers = $this->notModerators();
        $before = $this->rowCounts();
        $mirror = (array) DB::table('mirror')->first();
        $key = self::fixtureKeys()['other_mirror_public_key'];

        foreach ($callers as $who => $client) {
            $this->assertNull(Registry::mirrors($client), $who);
            $this->assertSame('not_allowed', Registry::addMirror($client, 'second', 'Second', 'https://second.test', $key), $who);
            $this->assertSame('not_allowed', Registry::removeMirror($client, 'jj-darkstars'), $who);
            $this->assertSame('not_allowed', Registry::enableMirror($client, 'jj-darkstars'), $who);
        }

        $this->assertSame($before, $this->rowCounts());
        $this->assertSame($mirror, (array) DB::table('mirror')->first());
        $this->assertSame(0, (int) DB::table('catalogue_state')->value('changes'));
        $this->assertCount(1, Registry::mirrors(Data::forUser(self::MODERATOR, 'aal2'))['mirrors']);
    }

    public function test_only_a_moderator_removes_an_archive_for_a_reason_other_than_withdrawing_it(): void
    {
        foreach ($this->notModerators() as $who => $client) {
            $this->assertSame('not_allowed', Removal::removeArchive($client, self::ARCHIVE, 'broken', 'note'), $who);
        }
        $this->assertSame('listed', DB::table('archive')->where('id', self::ARCHIVE)->value('state'));

        $this->assertSame('removed', Removal::removeArchive(Data::forUser(self::MODERATOR, 'aal2'), self::ARCHIVE, 'broken', null));
    }

    public function test_only_the_uploader_or_the_games_owner_withdraws_an_archive(): void
    {
        $this->assertSame('not_allowed', Removal::removeArchive(null, self::ARCHIVE, 'withdrawn', null));
        $this->assertSame('not_allowed', Removal::removeArchive(Data::forUser(self::STRANGER, 'aal1'), self::ARCHIVE, 'withdrawn', null));
        $this->assertSame('listed', DB::table('archive')->where('id', self::ARCHIVE)->value('state'));

        $this->assertSame('removed', Removal::removeArchive(Data::forUser(self::UPLOADER, 'aal1'), strtoupper(self::ARCHIVE), 'withdrawn', 'ignored'));
        $archive = DB::table('archive')->where('id', self::ARCHIVE)->first();
        $this->assertSame([self::UPLOADER, null], [$archive->removed_by, $archive->removal_note]);
    }

    public function test_only_a_moderator_dismisses_mismatch_reports(): void
    {
        foreach ($this->notModerators() as $who => $client) {
            $this->assertSame(0, Removal::dismissMismatches($client, self::ARCHIVE), $who);
        }
        $this->assertNull(DB::table('archive_mismatch')->value('handled_at'));

        $this->assertSame(1, Removal::dismissMismatches(Data::forUser(self::MODERATOR, 'aal2'), self::ARCHIVE));
    }

    public function test_only_a_moderator_sees_the_archive_moderation_list(): void
    {
        foreach ($this->notModerators() as $who => $client) {
            $this->assertNull(ArchivePages::moderation($client, ''), $who);
        }

        $this->assertCount(1, ArchivePages::moderation(Data::forUser(self::MODERATOR, 'aal2'), '')['reported']);
    }

    public function test_an_account_sees_only_its_own_uploads(): void
    {
        $this->assertSame([], ArchivePages::mine(null));
        $this->assertSame([], ArchivePages::mine(Data::forUser(self::STRANGER, 'aal1')));
        $this->assertSame([], ArchivePages::mine(Data::admin()));

        $this->assertSame([self::ARCHIVE], array_column(ArchivePages::mine(Data::forUser(self::UPLOADER, 'aal1')), 'id'));
    }

    public function test_only_a_maps_editors_see_its_mirror_status(): void
    {
        $this->assertNull(ArchivePages::forMap(null, self::MAP));
        $this->assertNull(ArchivePages::forMap(Data::forUser(self::STRANGER, 'aal1'), self::MAP));

        $this->assertCount(1, ArchivePages::forMap(Data::forUser(self::UPLOADER, 'aal1'), self::MAP));
        $this->assertCount(1, ArchivePages::forMap(Data::forUser(self::MODERATOR, 'aal2'), self::MAP));
    }

    public function test_an_upload_reservation_is_only_its_uploaders(): void
    {
        DB::table('archive')->update(['state' => 'uploading', 'listed_at' => null]);

        $this->assertNull(Uploads::reservation(null, self::ARCHIVE, 60));
        $this->assertNull(Uploads::reservation(self::STRANGER, self::ARCHIVE, 60));
        $this->assertSame('2099-01-01 00:00:00.000000', DB::table('archive')->value('reserved_until'));

        $this->assertSame('uploading', Uploads::reservation(self::UPLOADER, self::ARCHIVE, 60)['state']);
    }

    public function test_one_address_has_one_open_mismatch_report_per_archive_and_twenty_an_hour(): void
    {
        $this->assertSame('already', Mismatch::record(str_repeat('a', 64), ['version' => '3'], '203.0.113.5')['outcome']);

        DB::table('archive_mismatch')->update(['created_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'ip' => '198.51.100.7']);
        for ($n = 2; $n <= 20; $n++) {
            DB::table('archive_mismatch')->insert([
                'archive_id' => self::ARCHIVE, 'found' => '{}', 'ip' => '198.51.100.7', 'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                'handled_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        }
        DB::table('archive_mismatch')->whereNull('handled_at')->update(['handled_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

        $this->assertSame('rate_limited', Mismatch::record(str_repeat('a', 64), ['version' => '3'], '198.51.100.7')['outcome']);
        $this->assertSame(20, DB::table('archive_mismatch')->count());
    }

    public function test_the_data_client_no_longer_answers_the_mirror_functions(): void
    {
        $functions = [
            'store_catalogue', 'catalogue_source', 'record_mirror_report', 'set_mirror_health', 'moderation_mirrors',
            'moderation_add_mirror', 'moderation_remove_mirror', 'moderation_enable_mirror', 'begin_archive_upload',
            'archive_upload_status', 'remove_archive', 'report_archive_mismatch', 'dismiss_archive_mismatches',
            'moderation_archives', 'my_archives', 'map_mirror_status', 'map_mirror_sources', 'game_mirror_sources',
        ];
        foreach ($functions as $function) {
            try {
                Data::admin()->rpc($function);
                $this->fail($function.' answered');
            } catch (DataException $e) {
                $this->assertSame('PGRST202', $e->errorCode, $function);
            }
        }
    }
}
