<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a visitor typed in a search box, matched with MariaDB's full text
 * index in boolean mode (#989).
 *
 * - Every word is required, and matches the words it starts, so `glit` finds
 *   Glitters. Words are runs of letters and digits, so the operators boolean
 *   mode reads (`+ - < > ( ) ~ * " @`) never reach it from the visitor.
 * - Words in quotes must be next to each other, in order, and match whole.
 * - A word after a `-` must not be there.
 * - `or` between two words or quotes needs either.
 *
 * The index leaves out words shorter than {@see MIN_WORD} letters and the
 * {@see STOP_WORDS}, so a search for them would find nothing. A part with such
 * a word is matched with `regexp` on the same columns instead, from the start
 * of a word. SQLite, which the tests run on locally, has no full text index or
 * `regexp`, so there every part uses `like` anywhere in the text.
 *
 * MariaDB does not stem words, so `glittering` no longer finds Glitters.
 */
final class FullTextSearch
{
    /** `innodb_ft_min_token_size` on the hub's MariaDB, its default. */
    public const MIN_WORD = 3;

    /** InnoDB's default stop words, `information_schema.INNODB_FT_DEFAULT_STOPWORD`. */
    public const STOP_WORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it',
        'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'und', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'www',
    ];

    /**
     * Keep the rows whose text matches a search. A search with no word to
     * look for keeps nothing.
     *
     * @param  list<string>  $columns  the columns of the full text index, in its order
     */
    public static function where(Builder $query, array $columns, string $search): Builder
    {
        $clauses = self::clauses($search);
        if (! in_array(false, array_column($clauses, 'not'), true)) {
            return $query->whereRaw('1 = 0');
        }
        $fullText = DB::connection()->getDriverName() !== 'sqlite';
        $needed = [];
        $ruledOut = [];
        foreach ($clauses as $clause) {
            if ($fullText && self::indexed($clause)) {
                if ($clause['not']) {
                    $ruledOut[] = self::booleanTerm($clause);
                } else {
                    $needed[] = self::booleanTerm($clause);
                }

                continue;
            }
            if ($fullText) {
                // From the start of a word, as the index matches. A phrase wants whole words.
                $patterns = array_map(fn (array $alt) => '\\b'.implode('\\W+', $alt['words']).($alt['phrase'] ? '\\b' : ''), $clause['alts']);
                $test = 'concat_ws(\' \', '.implode(', ', $columns).') regexp ?';
            } else {
                $patterns = array_map(fn (array $alt) => '%'.implode('%', $alt['words']).'%', $clause['alts']);
                $test = '('.implode(" || ' ' || ", array_map(fn (string $column) => "coalesce({$column}, '')", $columns)).') like ?';
            }
            $sql = '('.implode(' or ', array_fill(0, count($patterns), $test)).')';
            $query->whereRaw(($clause['not'] ? 'not ' : '').$sql, $patterns);
        }
        $match = 'match('.implode(', ', $columns).') against (? in boolean mode)';
        if ($needed !== []) {
            $query->whereRaw($match, [implode(' ', [...array_map(fn ($term) => '+'.$term, $needed), ...array_map(fn ($term) => '-'.$term, $ruledOut)])]);
        } elseif ($ruledOut !== []) {
            // Boolean mode finds nothing with only words to leave out, so this asks for rows with none of them.
            $query->whereRaw('not '.$match, [implode(' ', $ruledOut)]);
        }

        return $query;
    }

    /**
     * The parts of a search, each needed (or, with `not`, ruled out). A part
     * holds the alternatives `or` joined, each a list of lower case words and
     * whether they are a phrase.
     *
     * @return list<array{not: bool, alts: list<array{words: list<string>, phrase: bool}>}>
     */
    public static function clauses(string $search): array
    {
        preg_match_all('/(-?)"([^"]*)"?|(-?)([^\s"]+)/u', $search, $matches, PREG_SET_ORDER);
        $clauses = [];
        $pendingOr = false;
        foreach ($matches as $match) {
            $quoted = ($match[4] ?? '') === '';
            $not = ($quoted ? $match[1] : $match[3]) === '-';
            $text = $quoted ? $match[2] : $match[4];
            if (! $quoted && ! $not && mb_strtolower($text) === 'or') {
                $pendingOr = $clauses !== [] && ! end($clauses)['not'];

                continue;
            }
            $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words === []) {
                continue;
            }
            // `v2.2` and `comet_catcher` are one part, their words next to each other.
            $alt = ['words' => $words, 'phrase' => $quoted];
            if ($pendingOr && ! $not) {
                $clauses[count($clauses) - 1]['alts'][] = $alt;
            } else {
                $clauses[] = ['not' => $not, 'alts' => [$alt]];
            }
            $pendingOr = false;
        }

        return $clauses;
    }

    /**
     * Whether the index holds every word of a part.
     *
     * @param  array{not: bool, alts: list<array{words: list<string>, phrase: bool}>}  $clause
     */
    private static function indexed(array $clause): bool
    {
        foreach ($clause['alts'] as $alt) {
            foreach ($alt['words'] as $word) {
                if (mb_strlen($word) < self::MIN_WORD || in_array($word, self::STOP_WORDS, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * One part as boolean mode reads it, without its `+` or `-`, such as
     * `glit*`, `"red desert"`, `(+comet* +catcher*)` or `(snow* desert*)`.
     *
     * @param  array{not: bool, alts: list<array{words: list<string>, phrase: bool}>}  $clause
     */
    private static function booleanTerm(array $clause): string
    {
        $alts = array_map(fn (array $alt) => match (true) {
            $alt['phrase'] => '"'.implode(' ', $alt['words']).'"',
            count($alt['words']) === 1 => $alt['words'][0].'*',
            default => '('.implode(' ', array_map(fn (string $word) => '+'.$word.'*', $alt['words'])).')',
        }, $clause['alts']);

        return count($alts) === 1 ? $alts[0] : '('.implode(' ', $alts).')';
    }
}
