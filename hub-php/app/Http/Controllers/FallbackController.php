<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

/**
 * An address no route takes, run inside the web middleware so the 404 page has
 * the visitor's session. Laravel answers a wrong method on a known address
 * with a 405, and an OPTIONS request there with the allowed methods, before
 * any fallback. A fallback for every method takes those first, so this gives
 * the same answers.
 */
final class FallbackController
{
    public function __invoke(Request $request, Router $router): Response
    {
        $methods = collect($router->getRoutes()->getRoutes())
            ->reject(fn (Route $route) => $route->isFallback)
            ->filter(fn (Route $route) => $route->matches($request, false))
            ->flatMap(fn (Route $route) => $route->methods())
            ->unique()
            ->values()
            ->all();
        if ($methods === []) {
            abort(404);
        }
        if ($request->isMethod('OPTIONS')) {
            return new Response('', 200, ['Allow' => implode(',', $methods)]);
        }

        throw new MethodNotAllowedHttpException($methods);
    }
}
