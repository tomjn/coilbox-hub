<?php

namespace App\Console\Commands;

use App\Domain\Games\Download;
use App\Domain\Links\SafeFetch;
use App\Domain\Maps\MapTables;
use App\Support\HubCache;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Adds the ZK Library's copy of each map as the map's first download source,
 * with its SHA-256. A copy is matched on its hash against `map.source_hash`,
 * the archive the hub's facts were read from, so a different build of a map
 * with the same filename is counted and left alone.
 *
 * Run by hand. It reads every page of the ZK Library before it writes, so a
 * failed page writes nothing. Running it again adds nothing twice.
 */
class MapsZklibDownloads extends Command
{
    public const API = 'https://api.zklib.nk0.dev';

    protected $signature = 'maps:zklib-downloads {--dry-run : Count what would change and write nothing}';

    protected $description = 'Add the ZK Library\'s copy of each map as a download source';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $files = $this->zklibFiles();
        if ($files === null) {
            return 1;
        }
        $this->line('Read '.count($files).' ZK Library files.');

        $maps = DB::table('map')->orderBy('map_name')->get(['id', 'map_name', 'slug', 'archive_filename', 'source_hash']);
        $byHash = [];
        $byFilename = [];
        foreach ($maps as $map) {
            $byHash[strtolower((string) $map->source_hash)] = $map;
            if ($map->archive_filename !== null) {
                $byFilename[strtolower((string) $map->archive_filename)] = $map;
            }
        }

        $counts = ['added' => 0, 'hashed' => 0, 'there' => 0, 'full' => 0, 'refused' => 0, 'other_build' => 0, 'unknown' => 0];
        $matched = [];
        foreach ($files as $file) {
            $map = $byHash[$file['sha256']] ?? null;
            if ($map === null) {
                $other = $byFilename[strtolower($file['name'])] ?? null;
                if ($other !== null) {
                    $counts['other_build']++;
                    $this->line(sprintf('%s: the ZK Library has another build of %s', $other->map_name, $file['name']));
                } else {
                    $counts['unknown']++;
                }

                continue;
            }
            $matched[(string) $map->id] = true;
            $outcome = $this->place($map, $file, $dry);
            $counts[$outcome]++;
            if ($outcome === 'full') {
                $this->line(sprintf('%s: already has %d download sources', $map->map_name, Download::MAX_DOWNLOADS));
            }
        }

        $zeroK = DB::table('map_download_source')->where('value', 'like', 'https://zero-k.info/content/maps/%')->distinct()->pluck('map_id')->all();
        $missing = count(array_filter($zeroK, fn ($id) => ! isset($matched[(string) $id])));

        $this->line(($dry ? 'Would add ' : 'Added ').$counts['added'].' ZK Library sources.');
        $this->line(($dry ? 'Would add ' : 'Added ').'a hash to '.$counts['hashed'].' ZK Library sources already listed.');
        $this->line($counts['there'].' maps already list their ZK Library copy.');
        $this->line($counts['full'].' maps have no room for another source.');
        $this->line($counts['refused'].' ZK Library sources break a column rule, so were left out.');
        $this->line($counts['other_build'].' ZK Library files are another build of a hub map, so were left out.');
        $this->line($counts['unknown'].' ZK Library files match no hub map.');
        $this->line($missing.' hub maps with a zero-k.info source have no ZK Library copy.');
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        }

        return 0;
    }

    /**
     * Every ZK Library file with a copy on its own CDN and a hash, or null
     * when a page could not be read.
     *
     * @return list<array{name: string, url: string, sha256: string}>|null
     */
    private function zklibFiles(): ?array
    {
        $files = [];
        // No limit: the API refuses one above its default of 10 here, though its docs say 40.
        $next = '/v1/maps/downloads?source=mirror';
        $seen = [];
        while ($next !== null) {
            if (isset($seen[$next])) {
                $this->error('The ZK Library sent the same page twice: '.$next);

                return null;
            }
            $seen[$next] = true;
            try {
                $response = Http::withHeaders(['User-Agent' => SafeFetch::userAgent()])->acceptJson()->get(self::API.$next);
            } catch (ConnectionException $e) {
                $this->error('The ZK Library could not be reached: '.$e->getMessage());

                return null;
            }
            $page = $response->json();
            if (! $response->successful() || ! is_array($page) || ! is_array($page['maps'] ?? null)) {
                $this->error('The ZK Library answered '.$response->status().' for '.$next);

                return null;
            }
            foreach ($page['maps'] as $map) {
                foreach (is_array($map['files'] ?? null) ? $map['files'] : [] as $file) {
                    $url = $file['zklibUrl'] ?? null;
                    $sha256 = is_string($file['sha256'] ?? null) ? strtolower($file['sha256']) : null;
                    $name = $file['name'] ?? null;
                    if (is_string($url) && str_starts_with($url, 'https://') && is_string($name) && $sha256 !== null
                        && preg_match('/^[0-9a-f]{64}\z/', $sha256) === 1) {
                        // Keyed by hash, so a file listed twice counts once.
                        $files[$sha256] = ['name' => $name, 'url' => $url, 'sha256' => $sha256];
                    }
                }
            }
            $link = $page['pagination']['next'] ?? null;
            $next = is_string($link) && str_starts_with($link, '/') ? $link : null;
        }

        return array_values($files);
    }

    /**
     * Put one copy first in its map's sources, or give a listed one its hash.
     *
     * @param  array{name: string, url: string, sha256: string}  $file
     * @return 'added'|'hashed'|'there'|'full'|'refused'
     */
    private function place(object $map, array $file, bool $dry): string
    {
        $outcome = DB::transaction(function () use ($map, $file, $dry) {
            $held = DB::table('map_download_source')->where('map_id', $map->id)->lockForUpdate()->get(['id', 'value', 'sha256']);
            $listed = $held->firstWhere('value', $file['url']);
            if ($listed !== null) {
                if ($listed->sha256 !== null) {
                    return 'there';
                }
                if (! $dry) {
                    DB::table('map_download_source')->where('id', $listed->id)->update(['sha256' => $file['sha256']]);
                }

                return 'hashed';
            }
            if ($held->count() >= Download::MAX_DOWNLOADS) {
                return 'full';
            }
            $row = [
                'map_id' => (string) $map->id, 'kind' => 'url', 'value' => $file['url'], 'filename' => $file['name'],
                'sha256' => $file['sha256'], 'sort_order' => 0,
            ];
            $violation = MapTables::violation('map_download_source', $row);
            if ($violation !== null) {
                $this->line(sprintf('%s: %s', $map->map_name, $violation));

                return 'refused';
            }
            if (! $dry) {
                DB::table('map_download_source')->where('map_id', $map->id)->increment('sort_order');
                DB::table('map_download_source')->insert($row);
            }

            return 'added';
        });
        if (! $dry && in_array($outcome, ['added', 'hashed'], true)) {
            HubCache::invalidate([HubCache::map((string) $map->slug)]);
        }

        return $outcome;
    }
}
