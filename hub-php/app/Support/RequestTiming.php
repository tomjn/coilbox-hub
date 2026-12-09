<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * What one request spent on the database and on {@see HubCache}, for the
 * `Server-Timing` header (#985). The `ServerTiming` middleware starts it at
 * the beginning of a request. Outside a request, such as in a queue worker,
 * nothing is counted.
 */
final class RequestTiming
{
    private bool $active = false;

    private int $queries = 0;

    private float $queryMs = 0.0;

    private int $hits = 0;

    private int $misses = 0;

    public function begin(): void
    {
        $this->active = true;
        $this->queries = 0;
        $this->queryMs = 0.0;
        $this->hits = 0;
        $this->misses = 0;
    }

    public function query(float $milliseconds): void
    {
        if ($this->active) {
            $this->queries++;
            $this->queryMs += $milliseconds;
        }
    }

    public function cache(bool $hit): void
    {
        if ($this->active) {
            $hit ? $this->hits++ : $this->misses++;
        }
    }

    /** The header value. `$appMs` is the whole request, measured by the caller. */
    public function header(float $appMs): string
    {
        $this->active = false;

        return sprintf(
            'app;dur=%.1f, db;dur=%.1f;desc="%s", cache;desc="%s"',
            $appMs,
            $this->queryMs,
            $this->queries.' '.Str::plural('query', $this->queries),
            $this->hits.' '.Str::plural('hit', $this->hits).', '.$this->misses.' '.Str::plural('miss', $this->misses),
        );
    }
}
