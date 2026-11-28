<?php

namespace Tests\Unit\Widgets;

use App\Domain\Widgets\WidgetFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The `@updateURL` header rule, kept the same as Coilbox's `update_url()` tests in `coilbox-springlua`. */
class WidgetFileTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function headers(): array
    {
        return [
            'plain' => ['-- @updateURL https://example.com/a.lua'],
            'no space after the dashes, spaces after' => ['--@updateURL https://example.com/a.lua  '],
            'several spaces and CRLF' => ["--   @updateURL   https://example.com/a.lua\r\nlocal x = 1\r\n"],
            'byte order mark' => ["\u{FEFF}-- @updateURL https://example.com/a.lua"],
            'after other lines' => ["-- A widget\nfunction widget:GetInfo() end\n-- @updateURL https://example.com/a.lua\n"],
            'a line with more on it is skipped' => ["-- @updateURL https://example.com/old.lua (old)\n-- @updateURL https://example.com/a.lua"],
        ];
    }

    #[DataProvider('headers')]
    public function test_reads_the_update_address(string $source): void
    {
        $this->assertSame('https://example.com/a.lua', WidgetFile::updateUrl($source));
    }

    public function test_only_the_first_header_counts(): void
    {
        $this->assertSame('https://example.com/one.lua', WidgetFile::updateUrl("-- @updateURL https://example.com/one.lua\n-- @updateURL https://example.com/two.lua"));
        // The first line counts even when it is not https, so a later https one is not read.
        $this->assertSame('http://example.com/a.lua', WidgetFile::updateUrl("-- @updateURL http://example.com/a.lua\n-- @updateURL https://example.com/a.lua"));
        $this->assertFalse(WidgetFile::isHttps('http://example.com/a.lua'));
        $this->assertFalse(WidgetFile::isHttps('https://'));
        $this->assertFalse(WidgetFile::isHttps('example.com/a.lua'));
    }

    /** @return array<string, array{string}> */
    public static function notHeaders(): array
    {
        return [
            'words after' => ['-- @updateURL https://example.com/a.lua is the latest'],
            'a tab then more' => ["-- @updateURL https://example.com/a.lua\tx"],
            'words before' => ['-- see @updateURL https://example.com/a.lua'],
            'after code' => ['local x = 1 -- @updateURL https://example.com/a.lua'],
            'indented' => ['  -- @updateURL https://example.com/a.lua'],
            'no space' => ['-- @updateURLhttps://example.com/a.lua'],
            'lower case' => ['-- @updateurl https://example.com/a.lua'],
            'block comment' => ['--[[ @updateURL https://example.com/a.lua ]]'],
            'no address' => ['-- @updateURL'],
            'a CR with no LF after it' => ["-- @updateURL https://example.com/a.lua\r"],
        ];
    }

    #[DataProvider('notHeaders')]
    public function test_a_line_with_anything_else_on_it_is_not_a_header(string $source): void
    {
        $this->assertNull(WidgetFile::updateUrl($source));
    }

    public function test_finds_get_info_in_its_usual_forms(): void
    {
        $this->assertNotNull(WidgetFile::getInfoAt('function widget:GetInfo() return {} end'));
        $this->assertNotNull(WidgetFile::getInfoAt('function GetInfo() return {} end'));
        $this->assertNotNull(WidgetFile::getInfoAt('widget.GetInfo = function() return {} end'));
        $this->assertNull(WidgetFile::getInfoAt('-- no GetInfo here, only the word'));
    }

    public function test_reads_plain_string_details_from_get_info(): void
    {
        $source = <<<'LUA'
            local name = "not this one"
            function widget:GetInfo()
              return {
                name      = "Unit \"stats\"",
                desc      = 'Shows unit stats on hover',
                author    = [[Someone]],
                license   = "GNU GPL, v2 or later",
                layer     = 0,
              }
            end
            LUA;

        $this->assertSame([
            'title' => 'Unit "stats"',
            'description' => 'Shows unit stats on hover',
            'author' => 'Someone',
            'licence' => 'GNU GPL, v2 or later',
        ], WidgetFile::details($source));
    }

    public function test_leaves_out_details_that_are_not_plain_strings(): void
    {
        $details = WidgetFile::details("function widget:GetInfo()\n  return { name = WIDGET_NAME, desc = \"\", author = \"A\" }\nend\nlicense = \"after the end\"\n");

        $this->assertSame(['title' => null, 'description' => null, 'author' => 'A', 'licence' => null], $details);
    }

    public function test_text_must_be_utf8_without_nul_bytes(): void
    {
        $this->assertTrue(WidgetFile::isText("-- é\n"));
        $this->assertFalse(WidgetFile::isText("\xff\xfe"));
        $this->assertFalse(WidgetFile::isText("a\0b"));
    }
}
