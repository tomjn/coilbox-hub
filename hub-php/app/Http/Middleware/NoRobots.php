<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks crawlers not to index or follow a download (#965). A crawler may find
 * a download address somewhere `robots.txt` and `rel="nofollow"` do not reach.
 */
final class NoRobots
{
    public const HEADER = 'noindex, nofollow';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Robots-Tag', self::HEADER);

        return $response;
    }
}
