<?php

namespace Tests\Feature\Mirrors;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Unit\Mirrors\MirrorFixtures;

/** `GET /api/v1/catalogue` and `catalogue.sig`, against the hub's database. */
class CatalogueApiTest extends TestCase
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

    /** @param array<string, mixed> $state */
    private function store(array $state): void
    {
        DB::table('catalogue_state')->update($state + ['next_key_public' => null]);
    }

    public function test_serves_the_stored_body_and_sig_unchanged(): void
    {
        $body = self::fixture('catalogue.json');
        $this->store(['body' => $body, 'sig' => self::fixture('catalogue.sig'), 'seq' => 1, 'next_seq' => 2, 'changes' => 4, 'built_changes' => 4]);

        $response = $this->get('/api/v1/catalogue');

        $response->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($body, $response->getContent());

        $sig = $this->get('/api/v1/catalogue.sig');
        $sig->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $this->assertSame(self::fixture('catalogue.sig'), $sig->getContent());
        $this->assertSame(2, (int) DB::table('catalogue_state')->value('next_seq'));
    }

    public function test_rebuilds_when_changes_moved_and_serves_the_new_body(): void
    {
        $this->store(['body' => 'old', 'sig' => 'oldsig', 'seq' => 1, 'next_seq' => 2, 'changes' => 5, 'built_changes' => 4]);

        $response = $this->get('/api/v1/catalogue');

        $response->assertOk();
        $this->assertNotSame('old', $response->getContent());
        $this->assertStringStartsWith('{"v":1,"seq":2,"generated_at":', $response->getContent());
        $state = DB::table('catalogue_state')->first();
        $this->assertSame(2, (int) $state->seq);
        $this->assertSame(5, (int) $state->built_changes);
        $this->assertSame($response->getContent(), $state->body);
    }

    public function test_sig_route_never_rebuilds(): void
    {
        $this->store(['body' => 'b', 'sig' => 's', 'seq' => 1, 'next_seq' => 2, 'changes' => 9, 'built_changes' => 1]);

        $this->get('/api/v1/catalogue.sig')->assertOk();

        $state = DB::table('catalogue_state')->first();
        $this->assertSame('b', $state->body);
        $this->assertSame(2, (int) $state->next_seq);
    }

    public function test_answers_503_when_nothing_is_stored_and_no_key_is_set(): void
    {
        config(['hub.mirrors.secret_key' => '']);

        $this->get('/api/v1/catalogue')->assertStatus(503)->assertJsonStructure(['error']);
        $this->get('/api/v1/catalogue.sig')->assertStatus(503)->assertJsonStructure(['error']);

        $this->assertNull(DB::table('catalogue_state')->value('body'));
        $this->assertSame(1, (int) DB::table('catalogue_state')->value('next_seq'));
    }
}
