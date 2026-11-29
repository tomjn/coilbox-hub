<?php

namespace Tests\Unit\Widgets;

use App\Domain\Widgets\WidgetAddress;
use App\Domain\Widgets\WidgetFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The page addresses a widget may have, kept the same as Coilbox's `widget_page()` tests in `coilbox-springlua`. */
class WidgetAddressTest extends TestCase
{
    private const GIST = 'https://gist.github.com/some-one/4275c7ddfeaa80accb6e327d86bfd1ad';

    private const FILE = 'https://github.com/blob/widgets/blob/main/luaui/a.lua';

    /** @return array<string, array{string}> */
    public static function gistEnds(): array
    {
        return [
            'nothing' => [''],
            'a slash' => ['/'],
            'an anchor' => ['#file-a-lua'],
            'a slash and anchor' => ['/#file-a-lua'],
            'a query' => ['?permalink_comment_id=1'],
            'all three' => ['/?x=1#file-a-lua'],
        ];
    }

    #[DataProvider('gistEnds')]
    public function test_a_gist_address_loses_its_slash_query_and_anchor(string $end): void
    {
        $this->assertSame(['address' => self::GIST, 'raw' => self::GIST.'/raw'], WidgetAddress::page(self::GIST.$end));
        $this->assertSame(self::GIST, WidgetFile::updateUrl('-- @updateURL '.self::GIST.$end));
    }

    /** @return array<string, array{string}> */
    public static function fileEnds(): array
    {
        return [
            'nothing' => [''],
            'a query' => ['?plain=1'],
            'a line' => ['#L10'],
            'lines' => ['#L10-L20'],
            'both' => ['?plain=1#L10'],
        ];
    }

    #[DataProvider('fileEnds')]
    public function test_a_github_file_page_loses_its_query_and_anchor(string $end): void
    {
        $raw = 'https://github.com/blob/widgets/raw/main/luaui/a.lua';
        $this->assertSame(['address' => self::FILE, 'raw' => $raw], WidgetAddress::page(self::FILE.$end));
        $this->assertSame(self::FILE, WidgetFile::updateUrl('-- @updateURL '.self::FILE.$end));
    }

    /** @return array<string, array{string}> */
    public static function otherAddresses(): array
    {
        $addresses = [
            'https://gist.github.com/someone/abc123/raw',
            'https://gist.github.com/someone/abc123/raw/a.lua',
            'https://gist.github.com/someone/abc123/ccbfbd7831fd14416aba11e87517e429bc118632',
            'https://gist.githubusercontent.com/someone/abc123/raw/a.lua',
            'https://gist.githubusercontent.com/someone/abc123',
            'https://gist.github.com/abc123',
            'https://gist.github.com/someone/',
            'https://gist.github.com//abc123',
            'https://gist.github.com/someone/starred',
            'https://gist.github.com/some_one/abc123',
            'https://gist.github.com/someone/abc123//',
            'https://Gist.GitHub.com/someone/abc123',
            'https://gist.github.com.example.com/someone/abc123',
            'https://example.com/someone/abc123/?x=1#top',
            'https://github.com/someone/widgets',
            'https://github.com/someone/widgets/raw/main/a.lua',
            'https://github.com/someone/widgets/tree/main/luaui',
            'https://github.com/someone/widgets/Blob/main/a.lua',
            'https://github.com/someone/widgets/blob/main',
            'https://github.com/someone/widgets/blob/main/',
            'https://github.com/someone/widgets/blob/main/luaui/',
            'https://github.com/someone/widgets/blob/main//a.lua',
            'https://github.com//widgets/blob/main/a.lua',
            'https://github.com/someone//blob/main/a.lua',
            'https://GitHub.com/someone/widgets/blob/main/a.lua',
            'https://raw.githubusercontent.com/someone/widgets/main/a.lua',
            'https://github.com.example.com/someone/widgets/blob/main/a.lua',
        ];

        return array_combine($addresses, array_map(fn (string $a) => [$a], $addresses));
    }

    #[DataProvider('otherAddresses')]
    public function test_other_addresses_are_not_widget_pages(string $address): void
    {
        $this->assertNull(WidgetAddress::page($address));
        $this->assertSame($address, WidgetFile::updateUrl('-- @updateURL '.$address));
    }
}
