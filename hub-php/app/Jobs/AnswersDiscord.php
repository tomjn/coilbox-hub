<?php

namespace App\Jobs;

use Illuminate\Http\Client\Response;
use RuntimeException;

/** What a firehose job does with Discord's answer. */
trait AnswersDiscord
{
    /**
     * True when Discord took the request or refused it for good. A rate limit
     * releases the job for as long as Discord says. A refusal fails the job,
     * because sending it again would be refused too. A server error throws,
     * so the job is tried again after its backoff.
     */
    private function settled(Response $response, string $what): bool
    {
        if ($response->status() === 429) {
            $this->release((int) ceil((float) $response->json('retry_after', 1)));

            return false;
        }
        if ($response->clientError()) {
            $this->fail(new RuntimeException('Discord refused the firehose '.$what.': '.$response->status().' '.$response->body()));

            return true;
        }
        $response->throw();

        return true;
    }
}
