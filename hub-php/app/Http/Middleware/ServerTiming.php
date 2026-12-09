<?php

namespace App\Http\Middleware;

use App\Support\RequestTiming;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a `Server-Timing` header to every web and API response (#985), so
 * browser dev tools and `curl -I` show how long the hub took to build it.
 * Streamed and file responses get it too. It covers the time until the
 * response was ready, not the time to send the body.
 */
final class ServerTiming
{
    public function __construct(private readonly RequestTiming $timing) {}

    public function handle(Request $request, Closure $next): Response
    {
        // `LARAVEL_START` is set by `public/index.php`. Tests and anything else
        // that boots Laravel differently count from here.
        $start = defined('LARAVEL_START') ? LARAVEL_START : microtime(true);
        $this->timing->begin();

        $response = $next($request);
        $response->headers->set('Server-Timing', $this->timing->header((microtime(true) - $start) * 1000));

        return $response;
    }
}
