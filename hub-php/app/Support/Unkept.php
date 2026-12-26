<?php

namespace App\Support;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * Carries a loader's answer past the cache store after
 * {@see HubCache::doNotKeep()}. A flexible rebuild runs after the response,
 * where nothing catches it, so it is never reported.
 */
final class Unkept extends Exception implements ShouldntReport
{
    public function __construct(public readonly mixed $value)
    {
        parent::__construct();
    }
}
