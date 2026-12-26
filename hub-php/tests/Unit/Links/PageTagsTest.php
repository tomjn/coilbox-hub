<?php

namespace Tests\Unit\Links;

use App\Domain\Links\PageTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PageTagsTest extends TestCase
{
    /** @return array<string, array{string, string, string}> Charset as a page writes it, PHP's name, a title. */
    public static function charsets(): array
    {
        return [
            'Shift_JIS' => ['Shift_JIS', 'SJIS', '日本語の題'],
            'GB2312' => ['gb2312', 'EUC-CN', '中文标题'],
            'GBK' => ['GBK', 'CP936', '中文标题'],
            'Big5' => ['Big5', 'BIG-5', '中文標題'],
        ];
    }

    #[DataProvider('charsets')]
    public function test_a_page_in_another_character_set_is_read(string $charset, string $encoding, string $title): void
    {
        $html = mb_convert_encoding('<html><head><meta charset="'.$charset.'"><title>'.$title.'</title></head></html>', $encoding, 'UTF-8');

        $this->assertSame($title, PageTags::parse($html, null)->title);
        $this->assertSame($title, PageTags::parse($html, 'text/html; charset='.$charset)->title);
    }

    public function test_an_unknown_character_set_is_read_as_utf8(): void
    {
        $this->assertSame('Title', PageTags::parse('<title>Title</title>', 'text/html; charset=nope-1')->title);
    }
}
