<?php

namespace App\Domain\Skins;

use App\Domain\Widgets\Widgets;
use App\Support\HubCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reading a listing's `skin.json` again (#976), for `skins:fetch` and the
 * "Fetch now" button. A new file replaces the listing's text. A listing whose
 * file cannot be read or is refused stays listed with the last good text.
 */
final class SkinRefetch
{
    public function __construct(private readonly SkinSource $source) {}

    /**
     * What happened, in a sentence for whoever asked, or null when no listed
     * skin has the id.
     *
     * @return array{ok: bool, message: string}|null
     */
    public function fetch(string $id): ?array
    {
        $row = DB::table('skin')->where('id', $id)->where('state', 'listed')
            ->first(['id', 'source_repo', 'sha256', 'etag', 'fetched_at', 'fetch_error', 'fetch_error_at']);
        if ($row === null) {
            return null;
        }
        // Without a hash, an unchanged answer would leave nothing recorded.
        $found = $this->source->check((string) $row->source_repo, $row->sha256 === null ? null : $row->etag);
        if (! $found['ok']) {
            self::write($id, [
                'fetch_error' => $found['message'],
                // When the failures began, so a later one keeps the time.
                'fetch_error_at' => Widgets::failingSince($row) ?? CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            return ['ok' => false, 'message' => $found['message']];
        }
        $values = ['fetched_at' => $found['fetched_at'], 'fetch_error' => null, 'fetch_error_at' => null];
        $changed = ! isset($found['unchanged']) && $found['sha256'] !== $row->sha256;
        if (! isset($found['unchanged'])) {
            $values += ['sha256' => $found['sha256'], 'size' => $found['size'], 'etag' => $found['etag']];
        }
        if ($changed) {
            $values += $found['details'] + ['updated_at' => $found['fetched_at']];
        }
        self::write($id, $values);

        return ['ok' => true, 'message' => $changed ? 'Fetched. skin.json has changed.' : 'Fetched. skin.json has not changed.'];
    }

    /**
     * Nothing is written if the listing was taken down while this was reading.
     *
     * @param  array<string, mixed>  $values
     */
    private static function write(string $id, array $values): void
    {
        DB::table('skin')->where('id', $id)->where('state', 'listed')->update($values);
        HubCache::invalidate([HubCache::skin($id)]);
    }
}
