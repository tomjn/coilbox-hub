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
        $words = array_map(fn (array $clause) => $clause['alts'][0]['words'], FullTextSearch::clauses('+glit* <red> (desert) ~snow @2'));

        $this->assertSame([['glit'], ['red'], ['desert'], ['snow'], ['2']], $words);
    }

    public function test_a_word_made_of_parts_is_one_part(): void
    {
        $this->assertSame([
            ['not' => false, 'alts' => [['words' => ['v2', '2'], 'phrase' => false]]],
            ['not' => false, 'alts' => [['words' => ['comet', 'catcher'], 'phrase' => false]]],
        ], FullTextSearch::clauses('v2.2 Comet_Catcher'));
    }

    public function test_quotes_minus_and_or(): void
    {
        $this->assertSame([
            ['not' => false, 'alts' => [['words' => ['red', 'desert'], 'phrase' => true]]],
            ['not' => true, 'alts' => [['words' => ['beherith'], 'phrase' => false]]],
            ['not' => false, 'alts' => [['words' => ['snow'], 'phrase' => false], ['words' => ['comet', 'catcher'], 'phrase' => false]]],
        ], FullTextSearch::clauses('"Red desert" -beherith snow OR comet_catcher'));
        // An `or` with nothing before it, or with a word left out before it, is dropped.
        $this->assertSame([
            ['not' => true, 'alts' => [['words' => ['the', 'yak'], 'phrase' => false]]],
            ['not' => false, 'alts' => [['words' => ['red'], 'phrase' => false]]],
        ], FullTextSearch::clauses('or -The_Yak or red'));
    }

    public function test_nothing_to_look_for(): void
    {
        $this->assertSame([], FullTextSearch::clauses(''));
        $this->assertSame([], FullTextSearch::clauses(' - "" ** or '));
    }
}
