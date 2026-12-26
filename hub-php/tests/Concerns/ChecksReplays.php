<?php

namespace Tests\Concerns;

use App\Domain\Replays\ReplayAnalyses;
use App\Jobs\CheckReplay;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Unit\Mirrors\MirrorFixtures;

/**
 * Real replay fixtures put through the real check (#663). Each
 * `<fixture>.summary.json` is what Coilbox's own reader gives for the replay
 * beside it.
 */
trait ChecksReplays
{
    use MirrorFixtures;

    private const USER = '11111111-1111-1111-1111-111111111111';

    private const BAR = '3d92086b0b2c592e3aea5585ff7aa2fa';

    private const SF = '9cf5d76a4468b019403831ac99faf0f7';

    /**
     * A mirror that takes replays, which a check fetches the file from, and the
     * hub's address and keys that go with it.
     */
    private function replayMirror(): void
    {
        config([
            'app.url' => 'https://hub.test',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
        ]);
        DB::table('mirror')->insert([
            'id' => 'jj-darkstars', 'name' => 'jj.darkstars.co.uk', 'base_url' => 'https://mirror.test',
            'public_key' => self::fixtureKeys()['mirror_public_key'], 'enabled' => true, 'healthy' => true,
            'takes_replays' => true, 'takes_engines' => true, 'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    private static function file(string $fixture): string
    {
        return file_get_contents(base_path('tests/Fixtures/replays/'.$fixture.'.sdfz'));
    }

    /** @return array<string, mixed> */
    private static function summary(string $fixture): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/replays/'.$fixture.'.summary.json')), true);
    }

    /**
     * A replay waiting for its check, uploaded by USER as `$name`, with the
     * mirror serving `$served`. `$bytes` replaces the fixture's file.
     */
    private function uploaded(string $gameId, string $fixture, array $summary, string $name, string|PromiseInterface|null $served = null, ?string $bytes = null): void
    {
        $bytes ??= self::file($fixture);
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'checking', 'uploader' => self::USER, 'sha256' => hash('sha256', $bytes),
            'size' => strlen($bytes), 'upload_mirror_id' => 'jj-darkstars', 'upload_id' => '33333333-3333-4333-8333-333333333333',
            'summary' => json_encode($summary, JSON_PRESERVE_ZERO_FRACTION), 'reserved_until' => null, 'received_at' => '2026-11-26 09:00:00.000000',
            'created_at' => '2026-11-26 09:00:00.000000', 'updated_at' => '2026-11-26 09:00:00.000000',
        ]);
        DB::table('replay_sender')->insert(['game_id' => $gameId, 'user_id' => self::USER, 'name' => $name, 'sent_at' => '2026-11-26 09:00:00.000000']);
        Http::fake(['https://mirror.test/replays/'.$gameId.'.sdfz' => $served instanceof PromiseInterface ? $served : Http::response($served ?? $bytes)]);
    }

    /**
     * The fixture's file with `NETMSG_MAPDRAW` packets added (#899), each just
     * after the stream reaches its frame, and the header's stream size moved
     * with them. Each drawing is `[frame, player, 'point', x, z, label]`,
     * `[frame, player, 'line', x1, z1, x2, z2]` or `[frame, player, 'erase', x, z]`,
     * in frame order.
     *
     * @param  list<list<int|string>>  $drawings
     */
    private static function withDrawings(string $fixture, array $drawings): string
    {
        $b = gzdecode(self::file($fixture));
        $at = 352 + unpack('V', $b, 304)[1];
        $end = $at + unpack('V', $b, 308)[1];
        $frame = -1;
        $out = substr($b, 0, $at);
        $added = '';
        $i = 0;
        while (true) {
            while ($i < count($drawings) && ($drawings[$i][0] <= $frame || $at >= $end)) {
                [$f, $player, $type] = $drawings[$i];
                $v = array_slice($drawings[$i++], 3);
                $payload = match ($type) {
                    'point' => chr(32).chr(14 + strlen($v[2])).chr($player).chr(0).pack('VV', $v[0], $v[1]).chr(0).$v[2]."\0",
                    'line' => chr(32).chr(21).chr($player).chr(2).pack('VVVV', ...$v).chr(0),
                    'erase' => chr(32).chr(12).chr($player).chr(1).pack('VV', ...$v),
                };
                $added .= pack('g', max(0, $f) / 30).pack('V', strlen($payload)).$payload;
            }
            if ($at >= $end) {
                break;
            }
            $out .= $added;
            $added = '';
            $len = unpack('V', $b, $at + 4)[1];
            $frame = match ($len > 0 ? ord($b[$at + 8]) : 0) {
                1 => unpack('l', $b, $at + 9)[1],
                2 => $frame + 1,
                default => $frame,
            };
            $out .= substr($b, $at, 8 + $len);
            $at += 8 + $len;
        }
        $out .= $added.substr($b, $end);

        return gzencode(substr_replace($out, pack('V', unpack('V', $b, 308)[1] + strlen($out) - strlen($b)), 308, 4));
    }

    private function check(string $gameId): void
    {
        (new CheckReplay($gameId))->handle();
    }

    /** The catalogue's Tumult, 7168 elmos square, the map the SplinterFaction replay was played on. */
    private function seedTumult(): void
    {
        $now = '2026-10-01 10:00:00.000000';
        DB::table('map')->insert([
            'id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'map_name' => 'Tumult', 'slug' => 'tumult', 'display_name' => 'Tumult',
            'width_elmos' => 7168, 'height_elmos' => 7168, 'world_height_min' => 0.0, 'world_height_max' => 100.0,
            'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h', 'source_archive' => 'tumult',
            'catalog_version' => 1, 'facts_digest' => 'd', 'seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * Keeps a match stats file for the SplinterFaction replay, and gives its hash.
     *
     * @param  array<string, mixed>  $file
     */
    private function keep(array $file): string
    {
        $bytes = gzencode(json_encode($file));
        $sha = hash('sha256', $bytes);
        $id = DB::table('replay_stats_submission')->insertGetId([
            'game_id' => self::SF, 'user_id' => self::USER, 'stats_version' => $file['statsVersion'], 'sha256' => $sha, 'size' => strlen($bytes),
            'state' => 'kept', 'sent_at' => '2026-12-06 10:00:00.000000', 'checked_at' => '2026-12-06 10:00:00.000000',
        ]);
        DB::table('replay_stats')->insert([
            'game_id' => self::SF, 'stats_version' => $file['statsVersion'], 'submission_id' => $id, 'sha256' => $sha,
            'size' => strlen($bytes), 'file' => $bytes, 'kept_at' => '2026-12-06 10:00:00.000000',
        ]);

        return $sha;
    }

    /** Uploads the SplinterFaction fixture unchanged and runs the real check on it. */
    private function checkSfTumult(): void
    {
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
    }

    /** Sends the SplinterFaction fixture's log for `$gameId` and runs the real check on it. */
    private function checkAnalysis(string $gameId = self::SF, string $user = self::USER): string
    {
        $events = file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.events.jsonl'));
        $id = DB::table('replay_analysis_submission')->insertGetId([
            'game_id' => $gameId, 'user_id' => $user, 'logger_version' => 6, 'sha256' => hash('sha256', $events),
            'size' => strlen($events), 'events' => $events, 'state' => 'checking', 'sent_at' => '2026-11-26 10:00:00.000000',
        ]);

        return ReplayAnalyses::check($id);
    }
}
