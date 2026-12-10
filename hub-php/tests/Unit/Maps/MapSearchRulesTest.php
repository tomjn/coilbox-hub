<?php

namespace Tests\Unit\Maps;

use App\Domain\Maps\Authors;
use PHPUnit\Framework\TestCase;

/**
 * The rules map credits are keyed by after their move (#599). Every expected
 * value here is what Postgres 17 answered for the same input on 19 November
 * 2026, from production's `author_key` and `author_credits` definitions.
 * Search moved to MariaDB's full text index in #989.
 */
class MapSearchRulesTest extends TestCase
{
    public function test_an_author_key_drops_clan_tags_and_unicode_punctuation_only(): void
    {
        $this->assertSame('beherith', Authors::key(' (BAR) Beherith! '));
        $this->assertSame('beherith', Authors::key('[teh]Beherith'));
        $this->assertSame('beherith', Authors::key('Beherith (mysterme@gmail.com)'));
        $this->assertSame('two words', Authors::key('{CLAN}  Two   Words ...'));
        $this->assertSame('ünïcödé–name', Authors::key('Ünïcödé–Name—'));
        $this->assertSame('', Authors::key('[only tag]'));
        $this->assertSame('', Authors::key(null));
        // Symbols are not punctuation.
        $this->assertSame('~x~', Authors::key('~x~'));
        $this->assertSame('€x€', Authors::key('€x€'));
        $this->assertSame('ēmoji 😀 name 😀', Authors::key('Ēmoji 😀 name 😀'));
        $this->assertSame('x', Authors::key('§x§'));
    }

    public function test_credits_split_on_ampersands_pluses_commas_and_the_word_and(): void
    {
        $this->assertSame(['a', 'b', 'c', 'd', 'e andy Sandman'], Authors::credits('a & b and c, d+e andy Sandman'));
        $this->assertSame(['Nixa', '[teh]Beherith'], Authors::credits('Nixa and [teh]Beherith'));
        $this->assertSame(['ANDY', 'Andrew'], Authors::credits('ANDY and Andrew'));
        $this->assertSame([], Authors::credits('   '));
        $this->assertSame([], Authors::credits(null));
    }

    public function test_a_merge_resolves_one_step(): void
    {
        $this->assertSame('beherith', Authors::resolve('beh', ['beh' => 'beherith']));
        $this->assertSame('icexuick', Authors::resolve('icexuick', ['beh' => 'beherith']));
    }
}
