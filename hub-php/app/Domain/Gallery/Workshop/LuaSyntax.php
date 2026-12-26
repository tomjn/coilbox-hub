<?php

namespace App\Domain\Gallery\Workshop;

use RuntimeException;

/**
 * Whether a text is whole Lua 5.1 by itself, the hub's half of coilbox's
 * `SpringLua::check_syntax`. The text is read and never run.
 *
 * Coilbox asks the real Lua 5.1 parser, so this follows its `llex.c` and
 * `lparser.c` rule by rule, with the limits that parser has. Two things differ:
 * - Registers are counted from above, and a zero byte outside a string or
 *   comment is refused. Either can only refuse Lua that coilbox accepts.
 * - The limits on how much one function compiles to are not checked. Lua that
 *   reaches one is far too long for {@see BarPack::PAYLOAD_CAP}, so the whole
 *   project is withheld.
 */
final class LuaSyntax
{
    /** Lua's LUAI_MAXCCALLS, the most blocks and expressions inside each other. */
    private const MAX_LEVELS = 200;

    /** Lua's LUAI_MAXVARS, the most locals one function has at a time. */
    private const MAX_LOCALS = 200;

    /** Lua's LUAI_MAXUPVALUES, the most outer locals one function uses. */
    private const MAX_UPVALUES = 60;

    /** One under Lua's MAXSTACK, which it refuses to reach. */
    private const MAX_REGISTERS = 249;

    /** Lua's LFIELDS_PER_FLUSH, how many list items a table holds in registers. */
    private const ITEMS_PER_FLUSH = 50;

    private const UNARY_PRIORITY = 8;

    /** Each binary operator's left and right priority. */
    private const BINARY = [
        '+' => [6, 6], '-' => [6, 6], '*' => [7, 7], '/' => [7, 7], '%' => [7, 7],
        '^' => [10, 9], '..' => [5, 4],
        '~=' => [3, 3], '==' => [3, 3], '<' => [3, 3], '<=' => [3, 3], '>' => [3, 3], '>=' => [3, 3],
        'and' => [2, 2], 'or' => [1, 1],
    ];

    private const RESERVED = [
        'and' => true, 'break' => true, 'do' => true, 'else' => true, 'elseif' => true, 'end' => true, 'false' => true,
        'for' => true, 'function' => true, 'if' => true, 'in' => true, 'local' => true, 'nil' => true, 'not' => true,
        'or' => true, 'repeat' => true, 'return' => true, 'then' => true, 'true' => true, 'until' => true, 'while' => true,
    ];

    private const DIGITS = '0123456789';

    private const WORD = self::DIGITS.'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_';

    private int $at = 0;

    private int $line = 1;

    /** The line the token before this one ended on. */
    private int $lastLine = 1;

    /** A reserved word or symbol as written, or 'name', 'string', 'number' or 'eof'. */
    private string $token = 'eof';

    private string $name = '';

    /** @var array{string, string}|null The token after this one, and its name */
    private ?array $ahead = null;

    /** Coilbox calls the parser from one level down. */
    private int $level = 1;

    /** How many functions the current one is inside. */
    private int $depth = 0;

    /** Registers the current function has in use. */
    private int $used = 0;

    /** Loops open in the current function. */
    private int $loops = 0;

    private bool $vararg = true;

    /** @var list<string> The current function's locals */
    private array $locals = [];

    /** @var list<array<int, true>> For each open function, the outer locals it uses */
    private array $upvalues = [[]];

    /** @var array<string, list<array{int, int}>> For each name, the locals in scope as [id, depth] */
    private array $scope = [];

    private int $nextId = 0;

    private function __construct(private readonly string $source) {}

    public static function isWhole(string $lua): bool
    {
        try {
            (new self($lua))->main();
        } catch (NotLua) {
            return false;
        }

        return true;
    }

    private function main(): void
    {
        $this->next();
        $this->chunk();
        $this->expect('eof');
    }

    private function fail(): never
    {
        throw new NotLua;
    }

    // Tokens

    private function next(): void
    {
        $this->lastLine = $this->line;
        [$this->token, $this->name] = $this->ahead ?? $this->scan();
        $this->ahead = null;
    }

    private function accept(string $token): bool
    {
        if ($this->token !== $token) {
            return false;
        }
        $this->next();

        return true;
    }

    private function expect(string $token): void
    {
        if ($this->token !== $token) {
            $this->fail();
        }
        if ($token !== 'eof') {
            $this->next();
        }
    }

    private function expectName(): string
    {
        $name = $this->name;
        $this->expect('name');

        return $name;
    }

    /** Move past `$length` bytes. Only whether two tokens share a line matters, so a run of line breaks counts once. */
    private function skip(int $length): void
    {
        if (strcspn($this->source, "\r\n", $this->at, $length) < $length) {
            $this->line++;
        }
        $this->at += $length;
    }

    /** @return array{string, string} */
    private function scan(): array
    {
        $s = $this->source;
        while (true) {
            $this->skip(strspn($s, " \t\v\f\r\n", $this->at));
            $c = $s[$this->at] ?? null;
            if ($c === null) {
                return ['eof', ''];
            }
            if (substr_compare($s, '--', $this->at, 2) !== 0) {
                break;
            }
            $this->at += 2;
            $level = $this->longBracket();
            if ($level !== null) {
                $this->longText($level);
            } else {
                $this->at += strcspn($s, "\r\n", $this->at);
            }
        }

        if (strspn($c, self::DIGITS) === 1 || ($c === '.' && strspn($s, self::DIGITS, $this->at + 1, 1) === 1)) {
            return $this->number();
        }
        $length = strspn($s, self::WORD, $this->at);
        if ($length > 0) {
            $word = substr($s, $this->at, $length);
            $this->at += $length;

            return isset(self::RESERVED[$word]) ? [$word, ''] : ['name', $word];
        }
        if ($c === '"' || $c === "'") {
            return $this->shortString($c);
        }
        if ($c === '[') {
            $level = $this->longBracket();
            if ($level !== null) {
                $this->longText($level);

                return ['string', ''];
            }
            if (($s[$this->at + 1] ?? '') === '=') {
                $this->fail();
            }
        }
        foreach (['...', '..', '==', '~=', '<=', '>='] as $symbol) {
            if (substr_compare($s, $symbol, $this->at, strlen($symbol)) === 0) {
                $this->at += strlen($symbol);

                return [$symbol, ''];
            }
        }
        $this->at++;

        return [$c, ''];
    }

    /** The level of the long bracket that opens here, or null. */
    private function longBracket(): ?int
    {
        if (($this->source[$this->at] ?? '') !== '[') {
            return null;
        }
        $level = strspn($this->source, '=', $this->at + 1);

        return ($this->source[$this->at + 1 + $level] ?? '') === '[' ? $level : null;
    }

    /** A long string or comment, from its opening bracket. */
    private function longText(int $level): void
    {
        $this->at += $level + 2;
        $end = strpos($this->source, ']'.str_repeat('=', $level).']', $this->at);
        if ($end === false) {
            $this->fail();
        }
        // Lua 5.1 refuses the nesting that Lua 5.0 allowed.
        if ($level === 0 && str_contains(substr($this->source, $this->at, $end - $this->at), '[[')) {
            $this->fail();
        }
        $this->skip($end - $this->at);
        $this->at += $level + 2;
    }

    /** @return array{string, string} */
    private function shortString(string $quote): array
    {
        $s = $this->source;
        $this->at++;
        while (true) {
            $this->at += strcspn($s, "\\\r\n".$quote, $this->at);
            $c = $s[$this->at] ?? '';
            if ($c === $quote) {
                $this->at++;

                return ['string', ''];
            }
            if ($c !== '\\' || ! isset($s[$this->at + 1])) {
                $this->fail();
            }
            $this->at++;
            $digits = strspn($s, self::DIGITS, $this->at, 3);
            if ($digits > 0) {
                if ((int) substr($s, $this->at, $digits) > 255) {
                    $this->fail();
                }
                $this->at += $digits;
            } else {
                $pair = substr($s, $this->at, 2);
                $this->skip($pair === "\r\n" || $pair === "\n\r" ? 2 : 1);
            }
        }
    }

    /** @return array{string, string} */
    private function number(): array
    {
        $s = $this->source;
        $start = $this->at;
        $this->at += strspn($s, self::DIGITS.'.', $this->at);
        if (strspn($s, 'eE', $this->at, 1) === 1) {
            $this->at++;
            $this->at += strspn($s, '+-', $this->at, 1);
        }
        $this->at += strspn($s, self::WORD, $this->at);
        // The C library's `strtod` reads the number, and it reads a hexadecimal exponent.
        $decimal = '(?:[0-9]++(?:\.[0-9]*+)?+|\.[0-9]++)(?:[eE][+-]?[0-9]++)?+';
        $hexadecimal = '0[xX][0-9a-fA-F]++(?:[pP][0-9]++)?+';
        if (preg_match("/^(?:{$hexadecimal}|{$decimal})$/D", substr($s, $start, $this->at - $start)) !== 1) {
            $this->fail();
        }

        return ['number', ''];
    }

    // Limits

    private function enter(): void
    {
        if (++$this->level > self::MAX_LEVELS) {
            $this->fail();
        }
    }

    /** Take registers. Whoever takes them puts `$used` back. */
    private function hold(int $registers): void
    {
        $this->used += $registers;
        if ($this->used > self::MAX_REGISTERS) {
            $this->fail();
        }
    }

    private function roomFor(int $locals): void
    {
        if (count($this->locals) + $locals > self::MAX_LOCALS) {
            $this->fail();
        }
    }

    /** Put a local in scope. */
    private function declare(string $name): void
    {
        $this->locals[] = $name;
        $this->scope[$name][] = [$this->nextId++, $this->depth];
    }

    /** Take the locals after the first `$keep` out of scope. */
    private function forget(int $keep): void
    {
        while (count($this->locals) > $keep) {
            $name = array_pop($this->locals);
            array_pop($this->scope[$name]);
            if ($this->scope[$name] === []) {
                unset($this->scope[$name]);
            }
        }
        $this->used = $keep;
    }

    /** Use a name. Every function between a local and its use has it as an upvalue. True for the function's own local. */
    private function resolve(string $name): bool
    {
        if (! isset($this->scope[$name])) {
            return false;
        }
        [$id, $owner] = $this->scope[$name][array_key_last($this->scope[$name])];
        for ($depth = $this->depth; $depth > $owner && ! isset($this->upvalues[$depth][$id]); $depth--) {
            $this->upvalues[$depth][$id] = true;
            if (count($this->upvalues[$depth]) > self::MAX_UPVALUES) {
                $this->fail();
            }
        }

        return $owner === $this->depth;
    }

    // Expressions. Each leaves `$used` as it was, and has made sure of one more register for its value.

    /** @param  int  $limit  It stops at an operator whose left priority is no higher than this */
    private function expression(int $limit = 0): void
    {
        $this->enter();
        $used = $this->used;
        if ($this->token === 'not' || $this->token === '-' || $this->token === '#') {
            $this->next();
            $this->expression(self::UNARY_PRIORITY);
        } else {
            $this->simple();
        }
        $this->hold(1);
        $this->used = $used;
        while (isset(self::BINARY[$this->token]) && self::BINARY[$this->token][0] > $limit) {
            $operator = $this->token;
            // `and` and `or` are done with the left side before they read the right.
            $this->hold($operator === 'and' || $operator === 'or' ? 0 : 1);
            $this->next();
            $this->expression(self::BINARY[$operator][1]);
            $this->used = $used;
        }
        $this->level--;
    }

    private function simple(): void
    {
        switch ($this->token) {
            case '...':
                if (! $this->vararg) {
                    $this->fail();
                }
                $this->next();
                break;
            case 'number':
            case 'string':
            case 'nil':
            case 'true':
            case 'false':
                $this->next();
                break;
            case '{':
                $this->table();
                break;
            case 'function':
                $this->next();
                $this->body();
                break;
            default:
                $this->primary();
        }
    }

    /** @return string 'local', 'global' (or an upvalue), 'index', 'call' or 'brackets' */
    private function primary(): string
    {
        $used = $this->used;
        if ($this->token === 'name') {
            $kind = $this->resolve($this->name) ? 'local' : 'global';
            $this->next();
        } else {
            $this->expect('(');
            $this->expression();
            $this->expect(')');
            $kind = 'brackets';
        }
        while (true) {
            switch ($this->token) {
                case '.':
                    $this->hold(2);
                    $this->next();
                    $this->expectName();
                    $kind = 'index';
                    break;
                case '[':
                    $this->hold(1);
                    $this->next();
                    $this->expression();
                    $this->hold(1);
                    $this->expect(']');
                    $kind = 'index';
                    break;
                case ':':
                    $this->hold(3);
                    $this->used--;
                    $this->next();
                    $this->expectName();
                    $this->arguments();
                    $kind = 'call';
                    break;
                case '(':
                case 'string':
                case '{':
                    $this->hold(1);
                    $this->arguments();
                    $kind = 'call';
                    break;
                default:
                    return $kind;
            }
            $this->used = $used;
        }
    }

    private function arguments(): void
    {
        if ($this->token === '{') {
            $this->table();
        } elseif ($this->token === 'string') {
            $this->hold(1);
            $this->next();
        } else {
            // Lua cannot tell a call from a new statement when the bracket starts a line.
            if ($this->token === '(' && $this->line !== $this->lastLine) {
                $this->fail();
            }
            $this->expect('(');
            if ($this->token !== ')') {
                $this->expressions();
            }
            $this->expect(')');
        }
    }

    /** One or more expressions, with a register held for each. Returns how many. */
    private function expressions(): int
    {
        $count = 0;
        do {
            $this->expression();
            $this->hold(1);
            $count++;
        } while ($this->accept(','));

        return $count;
    }

    private function table(): void
    {
        $used = $this->used;
        $this->hold(1);
        $this->expect('{');
        $items = 0;
        while ($this->token !== '}') {
            if ($this->token === 'name' && $this->ahead === null) {
                $this->ahead = $this->scan();
            }
            if ($this->token === '[' || ($this->token === 'name' && $this->ahead[0] === '=')) {
                $held = $this->used;
                if ($this->token === '[') {
                    $this->next();
                    $this->expression();
                    $this->expect(']');
                } else {
                    $this->next();
                }
                $this->hold(1);
                $this->expect('=');
                $this->expression();
                $this->used = $held;
            } else {
                $this->expression();
                $this->hold(1);
                if (++$items === self::ITEMS_PER_FLUSH) {
                    $this->used -= $items;
                    $items = 0;
                }
            }
            if (! $this->accept(',') && ! $this->accept(';')) {
                break;
            }
        }
        $this->expect('}');
        $this->used = $used;
    }

    /** A function from its parameters to its `end`. */
    private function body(bool $method = false): void
    {
        $outer = [$this->locals, $this->used, $this->loops, $this->vararg];
        [$this->locals, $this->used, $this->loops, $this->vararg] = [[], 0, 0, false];
        $this->upvalues[++$this->depth] = [];

        $this->expect('(');
        $names = $method ? ['self'] : [];
        if ($this->token !== ')') {
            do {
                if ($this->accept('...')) {
                    // Lua 5.1 also gives the function a local called `arg`.
                    $this->vararg = true;
                    $names[] = 'arg';
                } else {
                    $names[] = $this->expectName();
                }
                $this->roomFor(count($names));
            } while (! $this->vararg && $this->accept(','));
        }
        array_map($this->declare(...), $names);
        $this->hold(count($names));
        $this->expect(')');
        $this->chunk();
        $this->expect('end');

        $this->forget(0);
        unset($this->upvalues[$this->depth--]);
        [$this->locals, $this->used, $this->loops, $this->vararg] = $outer;
    }

    // Statements

    private function blockEnds(): bool
    {
        return in_array($this->token, ['else', 'elseif', 'end', 'until', 'eof'], true);
    }

    private function chunk(): void
    {
        $this->enter();
        $last = false;
        while (! $last && ! $this->blockEnds()) {
            $last = $this->statement();
            $this->accept(';');
            $this->used = count($this->locals);
        }
        $this->level--;
    }

    private function block(): void
    {
        $locals = count($this->locals);
        $this->chunk();
        $this->forget($locals);
    }

    /** @return bool Whether it has to be the last one in its block */
    private function statement(): bool
    {
        switch ($this->token) {
            case 'if':
                do {
                    $this->next();
                    $this->expression();
                    $this->expect('then');
                    $this->block();
                } while ($this->token === 'elseif');
                if ($this->accept('else')) {
                    $this->block();
                }
                $this->expect('end');

                return false;
            case 'while':
                $this->next();
                $this->expression();
                $this->expect('do');
                $this->loops++;
                $this->block();
                $this->loops--;
                $this->expect('end');

                return false;
            case 'do':
                $this->next();
                $this->block();
                $this->expect('end');

                return false;
            case 'for':
                $this->loops++;
                $this->forLoop();
                $this->loops--;

                return false;
            case 'repeat':
                $this->next();
                $this->loops++;
                $locals = count($this->locals);
                $this->chunk();
                $this->expect('until');
                $this->expression(); // It can use the locals of the block.
                $this->forget($locals);
                $this->loops--;

                return false;
            case 'function':
                $this->next();
                $this->functionStatement();

                return false;
            case 'local':
                $this->next();
                $this->localStatement();

                return false;
            case 'return':
                $this->next();
                if (! $this->blockEnds() && $this->token !== ';') {
                    $this->expressions();
                }

                return true;
            case 'break':
                $this->next();
                if ($this->loops === 0) {
                    $this->fail();
                }

                return true;
            default:
                $this->callOrAssignment();

                return false;
        }
    }

    private function forLoop(): void
    {
        $locals = count($this->locals);
        $this->next();
        $names = [$this->expectName()];
        if ($this->accept('=')) {
            $this->roomFor(4);
            $this->expression();
            $this->hold(1);
            $this->expect(',');
            $this->expression();
            $this->hold(1);
            if ($this->accept(',')) {
                $this->expression();
            }
            $this->hold(1);
        } else {
            while ($this->accept(',')) {
                $names[] = $this->expectName();
                $this->roomFor(3 + count($names));
            }
            $this->roomFor(4);
            $this->expect('in');
            $this->hold(max(0, 3 - $this->expressions()));
            $this->hold(3); // Lua makes sure it can call the iterator.
            $this->used -= 3;
        }
        // Lua keeps three locals of its own for the loop, under names no code can use.
        array_map($this->declare(...), ['(1)', '(2)', '(3)', ...$names]);
        $this->hold(count($names));
        $this->expect('do');
        $this->block();
        $this->expect('end');
        $this->forget($locals);
    }

    private function functionStatement(): void
    {
        $this->resolve($this->expectName());
        $this->hold(2);
        $method = false;
        while (! $method && ($this->token === '.' || $this->token === ':')) {
            $method = $this->token === ':';
            $this->next();
            $this->expectName();
        }
        $this->body($method);
        $this->hold(1);
    }

    private function localStatement(): void
    {
        if ($this->accept('function')) {
            $name = $this->expectName();
            $this->roomFor(1);
            $this->declare($name);
            $this->hold(1);
            $this->body();
            $this->hold(1);

            return;
        }
        $names = [];
        do {
            $names[] = $this->expectName();
            $this->roomFor(count($names));
        } while ($this->accept(','));
        $values = $this->accept('=') ? $this->expressions() : 0;
        $this->hold(max(0, count($names) - $values));
        array_map($this->declare(...), $names);
    }

    private function callOrAssignment(): void
    {
        $kind = $this->primary();
        if ($kind === 'call') {
            return;
        }
        $indexed = false;
        for ($targets = 1; true; $targets++) {
            if ($kind === 'call' || $kind === 'brackets') {
                $this->fail();
            }
            $indexed = $indexed || $kind === 'index';
            if ($kind === 'index') {
                $this->hold(2);
            } elseif ($kind === 'local' && $indexed) {
                $this->hold(1); // Lua may copy it, for a target before it that uses it.
            }
            if (! $this->accept(',')) {
                break;
            }
            $kind = $this->primary();
            if ($targets > self::MAX_LEVELS - $this->level) {
                $this->fail();
            }
        }
        $this->expect('=');
        $this->hold(max(0, $targets - $this->expressions()));
    }
}

/** Raised where a text stops being Lua. */
final class NotLua extends RuntimeException {}
