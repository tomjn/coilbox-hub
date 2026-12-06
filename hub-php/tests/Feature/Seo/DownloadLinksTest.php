<?php

namespace Tests\Feature\Seo;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Every download link in every view asks crawlers not to follow it (#965).
 * It reads the view files rather than pages, so a link added to any view
 * later is caught without a test that seeds its page.
 */
class DownloadLinksTest extends TestCase
{
    /**
     * A link is a download when it has the `download` attribute, goes through
     * a hub download route, or its words say "Download" and it leaves the hub.
     */
    private const DOWNLOAD_HREF = '#/download/|/mirror["?]|\.csv"#';

    /**
     * A link such as "download the replay data" that goes to a hub page,
     * which stays open to crawlers. Download routes are caught by their path.
     */
    private function toHubPage(string $attributes): bool
    {
        return preg_match('#\shref="/[^"]*"#', $attributes) === 1;
    }

    /** @return list<array{view: string, tag: string}> */
    private function downloadLinks(): array
    {
        $links = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            // Blade echoes can hold `->` and `=>`, which would end a tag early.
            $source = preg_replace(['/\{\{.*?\}\}/s', '/\{!!.*?!!\}/s'], 'X', $file->getContents());
            preg_match_all('#<a\b([^>]*)>(.*?)</a>#s', $source, $matches, PREG_SET_ORDER);
            foreach ($matches as [$whole, $attributes, $inner]) {
                $words = strip_tags($inner);
                if (preg_match('/\sdownload(\s|$|=)/', $attributes) === 1
                    || preg_match(self::DOWNLOAD_HREF, $attributes) === 1
                    || (preg_match('/\bdownload\b/i', $words) === 1 && ! $this->toHubPage($attributes))) {
                    $links[] = ['view' => $file->getRelativePathname(), 'tag' => $whole];
                }
            }
        }

        return $links;
    }

    public function test_every_download_link_is_nofollow(): void
    {
        $links = $this->downloadLinks();
        $this->assertNotSame([], $links);

        $missing = array_filter($links, fn (array $link) => preg_match('/\srel="[^"]*\bnofollow\b[^"]*"/', $link['tag']) !== 1);
        $this->assertSame([], array_values($missing), 'Download links without rel="nofollow"');
    }

    public function test_the_walk_finds_each_kind_of_download_link(): void
    {
        $views = array_column($this->downloadLinks(), 'view');
        foreach ([
            'maps/show.blade.php',
            'components/maps/downloads.blade.php',
            'components/maps/card.blade.php',
            'games/show.blade.php',
            'engines/show.blade.php',
            'replays/show.blade.php',
            'replays/data.blade.php',
            'components/replays/map-card.blade.php',
        ] as $view) {
            $this->assertContains($view, $views);
        }
    }

    public function test_the_mirror_search_links_are_nofollow(): void
    {
        // "Look for it on" names no download, so the walk cannot tell it is one.
        $this->assertStringContainsString('rel="nofollow noreferrer"', File::get(resource_path('views/components/maps/mirrors.blade.php')));
    }
}
