<?php

namespace App\Jobs;

use App\Domain\Firehose\Firehose;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Edits a firehose post about one map to show the minimap that arrived after
 * it. Queued by {@see Firehose} when a map's minimap is approved.
 */
class AddMinimapToPost implements ShouldQueue
{
    use AnswersDiscord;
    use Queueable;

    /** As {@see PostToDiscord}. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public function __construct(public readonly string $mapId) {}

    public function handle(): void
    {
        $url = (string) config('services.discord.firehose_webhook');
        if ($url === '') {
            return;
        }
        $post = DB::table('firehose_map_post')->where('map_id', $this->mapId)->first();
        $minimap = Firehose::minimapUrl($this->mapId);
        if ($post === null || $minimap === null) {
            return;
        }
        $embed = [...json_decode((string) $post->embed, true, flags: JSON_THROW_ON_ERROR), 'image' => ['url' => $minimap]];
        $response = Http::timeout(10)->connectTimeout(5)->patch(rtrim($url, '/').'/messages/'.$post->message_id, [
            'embeds' => [$embed],
            'allowed_mentions' => ['parse' => []],
        ]);
        if ($this->settled($response, 'edit')) {
            // Done, or refused for good, as when somebody deleted the post.
            DB::table('firehose_map_post')->where('map_id', $this->mapId)->delete();
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 540];
    }
}
