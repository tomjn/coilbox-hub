<?php

namespace Tests\Unit\Seo;

use App\Domain\Seo\Crawlers;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CrawlersTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function crawlers(): array
    {
        return [
            'Googlebot' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
            'bingbot' => ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)'],
            'Bytespider' => ['Mozilla/5.0 (Linux; Android 5.0) AppleWebKit/537.36 (KHTML, like Gecko) Mobile Safari/537.36 (compatible; Bytespider; spider-feedback@bytedance.com)'],
            'meta-externalagent' => ['meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)'],
            'facebookexternalhit' => ['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'],
            'a bot not named' => ['Mozilla/5.0 (compatible; SomeNewBot/0.1)'],
            'a crawler not named' => ['ExampleCrawler 1.0'],
        ];
    }

    /** @return array<string, array{0: ?string}> */
    public static function people(): array
    {
        return [
            'Firefox' => ['Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'],
            'a CUBOT phone' => ['Mozilla/5.0 (Linux; Android 10; CUBOT_X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36'],
            'curl' => ['curl/8.7.1'],
            'none' => [null],
            'empty' => [''],
        ];
    }

    #[DataProvider('crawlers')]
    public function test_a_crawler_is_known(string $userAgent): void
    {
        $this->assertTrue(Crawlers::is($userAgent));
    }

    #[DataProvider('people')]
    public function test_a_person_is_not_a_crawler(?string $userAgent): void
    {
        $this->assertFalse(Crawlers::is($userAgent));
    }
}
