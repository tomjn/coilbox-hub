<?php

namespace App\Jobs;

use App\Domain\Firehose\Firehose;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/** Sends one embed to the Discord firehose webhook. Built by {@see Firehose}. */
class PostToDiscord implements ShouldQueue
{
    use AnswersDiscord;
    use Queueable;

    /**
     * A rate limit releases the job for as long as Discord says, as often as
     * it says. Only errors count, three as {@see CheckReplay} allows.
     */
    public int $tries = 0;

    public int $maxExceptions = 3;

    /**
     * @param  array<string, mixed>  $embed
     * @param  string|null  $mapId  the map a post about one map shows the minimap of
     */
    public function __construct(public readonly array $embed, public readonly ?string $mapId = null) {}

    public function handle(): void
    {
        $url = (string) config('services.discord.firehose_webhook');
        if ($url === '') {
            return;
        }
        $embed = $this->embed;
        // Looked up as the post goes, so a minimap that arrived while the job waited is shown.
        $minimap = $this->mapId === null ? null : Firehose::minimapUrl($this->mapId);
        if ($minimap !== null) {
            $embed['image'] = ['url' => $minimap];
        }
        $awaiting = $this->mapId !== null && $minimap === null;
        $request = Http::timeout(10)->connectTimeout(5);
        if ($awaiting) {
            // Discord answers with the message, whose id the later edit needs, only when asked to wait.
            $request = $request->withQueryParameters(['wait' => 'true']);
        }
        $response = $request->post($url, [
            'embeds' => [$embed],
            // A name like "@everyone" in a post must not ping the channel.
            'allowed_mentions' => ['parse' => []],
        ]);
        if (! $this->settled($response, 'post') || ! $response->successful()) {
            return;
        }
        if ($awaiting) {
            Firehose::awaitMinimap((string) $this->mapId, (string) $response->json('id'), $embed);
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 540];
    }
}
