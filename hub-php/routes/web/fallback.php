<?php

use App\Http\Controllers\FallbackController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// An address no route takes. Without this, Laravel answers before the session
// starts, so the 404 page's header would show a signed in visitor as signed
// out. Every method, with no CSRF check, so a POST to a missing page is still a
// 404 and not a 419. API addresses are left out and keep their JSON answers.
Route::any('{fallbackPlaceholder}', FallbackController::class)
    ->where('fallbackPlaceholder', '(?!api/).*')
    ->withoutMiddleware(PreventRequestForgery::class)
    ->fallback();
