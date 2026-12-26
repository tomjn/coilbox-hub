<?php

namespace Tests\Unit;

use App\Support\HubCache;
use App\Support\RequestTiming;
use Closure;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

class HubCacheTest extends TestCase
{
    public function test_a_value_is_loaded_once_then_served_from_the_cache(): void
    {
        $calls = 0;
        $load = function () use (&$calls) {
            $calls++;

            return 'value';
        };
        $this->assertSame('value', HubCache::remember('k', ['items'], 60, $load));
        $this->assertSame('value', HubCache::remember('k', ['items'], 60, $load));
        $this->assertSame(1, $calls);
    }

    public function test_null_is_cached_too(): void
    {
        $calls = 0;
        HubCache::remember('k', ['items'], 60, function () use (&$calls) {
            $calls++;

            return null;
        });
        $this->assertNull(HubCache::remember('k', ['items'], 60, fn () => 'loaded again'));
        $this->assertSame(1, $calls);
    }

    public function test_invalidating_a_tag_reloads_every_entry_that_named_it(): void
    {
        HubCache::remember('a', ['items', 'item:1'], 60, fn () => 'old a');
        HubCache::remember('b', ['maps'], 60, fn () => 'old b');

        HubCache::invalidate(['item:1', 'item:1']);

        $this->assertSame('new a', HubCache::remember('a', ['items', 'item:1'], 60, fn () => 'new a'));
        $this->assertSame('old b', HubCache::remember('b', ['maps'], 60, fn () => 'new b'));
    }

    /** Memcached can evict a version key. That must never bring an old entry back. */
    public function test_an_evicted_tag_version_does_not_revive_a_stale_entry(): void
    {
        HubCache::remember('a', ['items'], 60, fn () => 'first');
        HubCache::invalidate(['items']);
        HubCache::remember('a', ['items'], 60, fn () => 'second');

        Cache::forget('hub-tag:'.sha1('items'));

        $this->assertSame('third', HubCache::remember('a', ['items'], 60, fn () => 'third'));
    }

    public function test_a_flexible_entry_inside_its_fresh_period_is_served_without_a_rebuild(): void
    {
        $timing = $this->timing();
        HubCache::flexible('k', ['maps'], 60, 60, fn () => 'first');
        $this->travel(59)->seconds();

        $this->assertSame('first', HubCache::flexible('k', ['maps'], 60, 60, fn () => 'second'));
        $this->assertCount(0, app(DeferredCallbackCollection::class));
        $this->assertStringContainsString('cache;desc="1 hit, 1 miss"', $timing->header(0));
    }

    public function test_an_expired_flexible_entry_is_served_once_while_a_rebuild_waits_for_the_response(): void
    {
        $timing = $this->timing();
        HubCache::flexible('k', ['maps'], 60, 60, fn () => 'first');
        $this->travel(61)->seconds();

        $calls = 0;
        $load = function () use (&$calls) {
            $calls++;

            return 'second';
        };
        $this->assertSame('first', HubCache::flexible('k', ['maps'], 60, 60, $load));
        $this->assertSame(0, $calls);
        $this->assertStringContainsString('cache;desc="1 hit, 1 miss"', $timing->header(0));

        app(DeferredCallbackCollection::class)->invoke();

        $this->assertSame(1, $calls);
        $this->assertSame('second', HubCache::flexible('k', ['maps'], 60, 60, fn () => 'third'));
    }

    public function test_a_flexible_entry_past_its_stale_period_is_rebuilt_before_it_is_served(): void
    {
        HubCache::flexible('k', ['maps'], 60, 60, fn () => 'first');
        $this->travel(121)->seconds();

        $this->assertSame('second', HubCache::flexible('k', ['maps'], 60, 60, fn () => 'second'));
        $this->assertCount(0, app(DeferredCallbackCollection::class));
    }

    /** An invalidated entry is never served stale, even inside its fresh period. */
    public function test_invalidating_a_tag_rebuilds_a_flexible_entry_before_it_is_served(): void
    {
        HubCache::flexible('k', ['maps'], 60, 60, fn () => 'first');
        $this->travel(61)->seconds();
        $timing = $this->timing();

        HubCache::invalidate(['maps']);

        $this->assertSame('second', HubCache::flexible('k', ['maps'], 60, 60, fn () => 'second'));
        $this->assertCount(0, app(DeferredCallbackCollection::class));
        $this->assertStringContainsString('cache;desc="0 hits, 1 miss"', $timing->header(0));
    }

    public function test_a_flexible_entry_caches_null_too(): void
    {
        HubCache::flexible('k', ['maps'], 60, 60, fn () => null);

        $this->assertNull(HubCache::flexible('k', ['maps'], 60, 60, fn () => 'loaded again'));
    }

    public function test_an_answer_marked_not_to_keep_is_returned_and_loaded_again(): void
    {
        $this->assertSame('partial', HubCache::remember('k', ['maps'], 60, $this->partial('partial')));
        $this->assertSame('whole', HubCache::remember('k', ['maps'], 60, fn () => 'whole'));
    }

    public function test_an_inner_answer_not_to_keep_keeps_no_outer_entry_either(): void
    {
        $outer = fn () => 'page with '.HubCache::remember('inner', ['maps'], 60, $this->partial('part of it'));

        $this->assertSame('page with part of it', HubCache::remember('outer', ['maps'], 60, $outer));
        $this->assertSame('loaded again', HubCache::remember('inner', ['maps'], 60, fn () => 'loaded again'));
        $this->assertSame('rebuilt', HubCache::remember('outer', ['maps'], 60, fn () => 'rebuilt'));
    }

    public function test_a_clean_load_after_one_not_kept_is_stored(): void
    {
        HubCache::remember('k', ['maps'], 60, $this->partial('partial'));
        HubCache::remember('k', ['maps'], 60, fn () => 'whole');

        $this->assertSame('whole', HubCache::remember('k', ['maps'], 60, fn () => 'loaded again'));
    }

    public function test_an_answer_not_to_keep_counts_as_a_miss(): void
    {
        $timing = $this->timing();
        HubCache::remember('k', ['maps'], 60, $this->partial('partial'));

        $this->assertStringContainsString('cache;desc="0 hits, 1 miss"', $timing->header(0));
    }

    public function test_a_flexible_answer_not_to_keep_is_returned_and_loaded_again(): void
    {
        $this->assertSame('partial', HubCache::flexible('k', ['maps'], 60, 60, $this->partial('partial')));
        $this->assertSame('whole', HubCache::flexible('k', ['maps'], 60, 60, fn () => 'whole'));
    }

    public function test_a_flexible_rebuild_not_to_keep_leaves_the_old_entry(): void
    {
        HubCache::flexible('k', ['maps'], 60, 60, fn () => 'first');
        $this->travel(61)->seconds();
        Exceptions::fake();

        HubCache::flexible('k', ['maps'], 60, 60, $this->partial('partial'));
        app(DeferredCallbackCollection::class)->invoke();

        $this->assertSame('first', HubCache::flexible('k', ['maps'], 60, 60, fn () => 'third'));
        Exceptions::assertReportedCount(0);
    }

    public function test_a_load_that_throws_stores_nothing(): void
    {
        try {
            HubCache::remember('k', ['maps'], 60, fn () => throw new RuntimeException('failed'));
            $this->fail('The failure did not reach the caller.');
        } catch (RuntimeException) {
        }

        $this->assertSame('whole', HubCache::remember('k', ['maps'], 60, fn () => 'whole'));
    }

    /** A load that hid a failed read. */
    private function partial(string $value): Closure
    {
        return function () use ($value) {
            HubCache::doNotKeep();

            return $value;
        };
    }

    private function timing(): RequestTiming
    {
        $timing = app(RequestTiming::class);
        $timing->begin();

        return $timing;
    }
}
