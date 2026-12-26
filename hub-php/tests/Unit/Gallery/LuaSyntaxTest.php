<?php

namespace Tests\Unit\Gallery;

use App\Domain\Gallery\Workshop\LuaSyntax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each answer here is the one coilbox's own Lua 5.1 parser gives. */
class LuaSyntaxTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function whole(): iterable
    {
        $sources = [
            '', 'x = 1', 'do end', 'f()', 'f"a"', 'f{1}', 'a.b:c(1).d = 2', 'a, b.c = 1',
            'local a, b = ...', 'local function f(a, ...) return ... end', 'function a.b:c() return self end',
            'return', 'return 1, 2;', 'do return end x = 1', 'while x do break end', 'for i = 1, 2 do if i then break end end',
            'for i = 1, 2, 3 do end', 'for k, v in pairs(t) do end', 'repeat local a = 1 until a',
            'if a then elseif b then else end', 't = { 1, a = 2, [3] = 4; f(), ... }',
            'x = not a == -b ^ -#c .. "d" and 1 or 2',
            'goto = 1', 'x = 1 -- the end', "--[==[ a\n]] ]==] x = 1", '--[=x', 'x = [==[ ]] ]=] ]==]',
            'x = "a\\"\\065\\255\\'."\n".'b"', 'x = .5 + 3. + 1e5 + 1E-5 + 0x1F + 0x1p4', "f(\nx)",
            "t = { f\n(x) }", // Lua reads one token ahead here, so it does not see the line break.
        ];
        foreach ($sources as $source) {
            yield $source => [$source];
        }
    }

    #[DataProvider('whole')]
    public function test_whole_lua(string $source): void
    {
        $this->assertTrue(LuaSyntax::isWhole($source));
    }

    /** @return iterable<string, array{string}> */
    public static function broken(): iterable
    {
        $sources = [
            'local x =', 'for _ in pairs({}) do', 'x', 'x = = 1', 'end', '(f())', '(a) = 1', 'f() = 1', '; x = 1', 'x = 1;; y = 2',
            'end)() end', 'end)() x = 1; (function()',
            'return 1 x = 2', 'break', 'while x do break x = 1 end', 'while x do f(function() break end) end',
            'function f() return ... end', 'function f(..., a) end',
            'x = [[', 'x = [==[ ]=]', '--[[', '--[=[ ]]', 'x = [[ [[ ]]', 'x = [=', "x = 'a\nb'", 'x = "a', 'x = "\\256"', 'x = "a\\',
            "\x1bLua", "\u{FEFF}x = 1", "x = 1\0", '#!lua',
            '::a::', 'goto done', 'x = 1 // 2', 'x = 1 & 2', 'x = 1 | 2', 'x = ~1', 'x = 1 << 2', 'local a <const> = 1',
            "f\n(x)", 'x = 0x', 'x = 1e', 'x = 3..2', 'x = 1a',
        ];
        foreach ($sources as $source) {
            yield json_encode($source) => [$source];
        }
    }

    #[DataProvider('broken')]
    public function test_broken_lua(string $source): void
    {
        $this->assertFalse(LuaSyntax::isWhole($source));
    }

    /** @return iterable<string, array{\Closure(int): string, int}> */
    public static function limits(): iterable
    {
        $names = fn (int $n) => implode(',', array_map(fn ($i) => "a{$i}", range(1, $n)));
        yield 'blocks' => [fn (int $n) => str_repeat('do ', $n).str_repeat('end ', $n), 198];
        yield 'brackets' => [fn (int $n) => 'x = '.str_repeat('(', $n).'1'.str_repeat(')', $n), 197];
        yield 'targets' => [fn (int $n) => implode(',', array_fill(0, $n, 'a')).' = 1', 199];
        yield 'locals' => [fn (int $n) => 'local '.$names($n), 200];
        yield 'parameters beside the hidden arg' => [fn (int $n) => "function f({$names($n)}, ...) end", 199];
        yield 'loop variables beside the three hidden ones' => [fn (int $n) => "for {$names($n)} in x do end", 197];
        yield 'outer locals' => [fn (int $n) => "local {$names($n)} function f() return function() x = {{$names($n)}} end end", 60];
        yield 'arguments' => [fn (int $n) => 'f('.implode(',', array_fill(0, $n, '1')).')', 248];
    }

    #[DataProvider('limits')]
    public function test_each_limit_lua_has(\Closure $source, int $most): void
    {
        $this->assertTrue(LuaSyntax::isWhole($source($most)));
        $this->assertFalse(LuaSyntax::isWhole($source($most + 1)));
    }

    public function test_a_long_import_nested_far_too_deep_is_refused(): void
    {
        foreach (['(', '{', '- ', 'function() x = '] as $opens) {
            $this->assertFalse(LuaSyntax::isWhole('x = '.str_repeat($opens, intdiv(500_000, strlen($opens)))));
        }
    }
}
