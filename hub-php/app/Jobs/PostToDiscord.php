<?php

namespace App\Jobs;

use App\Domain\Firehose\Firehose;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Sends one embed to the Discord firehose webhook. Built by {@see Firehose}. */
class PostToDiscord implements ShouldQueue
{
    use Queueable;

    /**
     * A rate limit releases the job for as long as Discord says, as often as
     * it says. Only errors count, three as {@see CheckReplay} allows.
     */
    public int $tries = 0;

    public int $maxExceptions = 3;

    /** @param  array<string, mixed>  $embed */
    public function __construct(public readonly array $embed) {}

    public function handle(): void
    {
        $url = (string) config('services.discord.firehose_webhook');
        if ($url === '') {
            return;
        }
        $response = Http::timeout(10)->connectTimeout(5)->post($url, [
            'embeds' => [$this->embed],
            // A name like "@everyone" in a post must not ping the channel.
            'allowed_mentions' => ['parse' => []],
        ]);
        if ($response->status() === 429) {
            $this->release((int) ceil((float) $response->json('retry_after', 1)));

            return;
        }
        if ($response->clientError()) {
            // A deleted webhook or a refused post. Sending it again would be refused too.
            $this->fail(new RuntimeException('Discord refused the firehose post: '.$response->status().' '.$response->body()));

            return;
        }
        $response->throw();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 540];
    }
}
