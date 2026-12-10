<?php

namespace Tests\Unit;

use App\Support\FullTextSearch;
use PHPUnit\Framework\TestCase;

/** How a visitor's words become the parts of a full text search (#989). */
class FullTextSearchTest extends TestCase
{
    public function test_each_word_is_needed_as_the_start_of_a_word(): void
    {
        $this->assertSame([
            ['not' => false, 'alts' => [['words' => ['comet'], 'phrase' => false]]],
            ['not' => false, 'alts' => [['words' => ['catcher'], 'phrase' => false]]],
        ], FullTextSearch::clauses('Comet  CATCHER'));
    }

    public function test_the_operators_boolean_mode_reads_never_reach_it(): void
    {
        $words = array_merge(...array_map(fn (array $clause) => $clause['alts'][0]['words'], FullTextSearch::clauses('+glit* <red> (desert) ~snow @2 v2.2')));

        $this->assertSame(['glit', 'red', 'desert', 'snow', '2', 'v2', '2'], $words);
    }

    public function test_quotes_minus_and_or(): void
    {
        $this->assertSame([
            ['not' => false, 'alts' => [['words' => ['red', 'desert'], 'phrase' => true]]],
            ['not' => true, 'alts' => [['words' => ['beherith'], 'phrase' => false]]],
            ['not' => false, 'alts' => [['words' => ['snow'], 'phrase' => false], ['words' => ['comet', 'catcher'], 'phrase' => true]]],
        ], FullTextSearch::clauses('"Red desert" -beherith snow OR comet_catcher'));
        // A word made of parts is kept whole when ruled out.
        $this->assertSame([['not' => true, 'alts' => [['words' => ['the', 'yak'], 'phrase' => true]]]], FullTextSearch::clauses('-The_Yak'));
    }

    public function test_nothing_to_look_for(): void
    {
        $this->assertSame([], FullTextSearch::clauses(''));
        $this->assertSame([], FullTextSearch::clauses(' - "" ** or '));
    }
}
