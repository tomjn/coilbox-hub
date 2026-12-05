<?php

namespace Tests\Feature\Mirrors;

use App\Domain\Mirrors\HubKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Unit\Mirrors\MirrorFixtures;

/** `mirrors:catalogue` and `mirrors:status`, against the hub's database. */
class MirrorCommandsTest extends TestCase
{
    use MirrorFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'],
            'hub.mirrors.next_secret_key' => '',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function mirror(string $id, array $overrides = []): void
    {
        DB::table('mirror')->insert($overrides + [
            'id' => $id, 'name' => $id, 'base_url' => 'https://'.$id.'.test', 'public_key' => self::fixtureKeys()['mirror_public_key'],
            'enabled' => true, 'healthy' => true, 'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    public function test_catalogue_command_prints_the_seq(): void
    {
        DB::table('catalogue_state')->update(['next_seq' => 7]);

        $this->artisan('mirrors:catalogue')->expectsOutputToContain('catalogue seq 7')->assertExitCode(0);

        $this->assertSame(7, (int) DB::table('catalogue_state')->value('seq'));
    }

    public function test_status_lists_mirrors_waiting_for_the_next_key(): void
    {
        config(['hub.mirrors.next_secret_key' => self::fixtureKeys()['rotated_hub_secret_key']]);
        $public = HubKeys::fromConfig()->nextKey()['public_key'];
        $this->mirror('a', ['last_report_at' => '2026-11-17 10:00:00.000000', 'last_catalogue_seq' => 5, 'last_catalogue_generated_at' => 1794787200]);
        $this->mirror('b', ['healthy' => false]);
        $this->mirror('c', ['last_report_at' => '2026-11-17 10:00:00.000000', 'last_catalogue_seq' => 9, 'last_catalogue_generated_at' => 1794787200]);
        $this->mirror('d', ['enabled' => false, 'healthy' => false]);
        DB::table('catalogue_state')->update([
            'seq' => 9, 'body' => '{}', 'changes' => 1, 'built_changes' => 1, 'next_key_public' => $public, 'next_key_since_seq' => 8,
        ]);

        $this->artisan('mirrors:status')
            ->expectsOutputToContain('next key since seq 8')
            ->expectsOutputToContain('waiting for: a, b')
            ->assertExitCode(0);
    }

    public function test_status_says_safe_once_every_enabled_mirror_has_the_next_key(): void
    {
        config(['hub.mirrors.next_secret_key' => self::fixtureKeys()['rotated_hub_secret_key']]);
        $public = HubKeys::fromConfig()->nextKey()['public_key'];
        $this->mirror('a', ['last_catalogue_seq' => 8]);
        $this->mirror('b', ['enabled' => false, 'healthy' => false]);
        DB::table('catalogue_state')->update([
            'seq' => 8, 'body' => '{}', 'changes' => 1, 'built_changes' => 1, 'next_key_public' => $public, 'next_key_since_seq' => 8,
        ]);

        $this->artisan('mirrors:status')->expectsOutputToContain('safe to switch keys')->assertExitCode(0);
    }

    public function test_catalogue_command_fails_without_a_key(): void
    {
        config(['hub.mirrors.secret_key' => '']);

        $this->artisan('mirrors:catalogue')->expectsOutputToContain('HUB_MIRROR_SECRET_KEY')->assertExitCode(1);

        $this->assertNull(DB::table('catalogue_state')->value('body'));
    }
}
