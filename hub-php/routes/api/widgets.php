<?php

use App\Http\Controllers\Widgets\WidgetApiController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::post('widgets', [WidgetApiController::class, 'store']);
Route::options('widgets', fn () => Api::preflight());
Route::get('widgets/{id}', [WidgetApiController::class, 'show']);
Route::options('widgets/{id}', fn () => Api::preflight());
Route::post('widgets/{id}/installed', [WidgetApiController::class, 'installed']);
Route::options('widgets/{id}/installed', fn () => Api::preflight());
