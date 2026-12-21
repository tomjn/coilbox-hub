<?php

use App\Http\Controllers\Widgets\WidgetApiController;
use Illuminate\Support\Facades\Route;

Route::post('widgets', [WidgetApiController::class, 'store']);
Route::options('widgets', [WidgetApiController::class, 'preflight']);
Route::get('widgets/{id}', [WidgetApiController::class, 'show']);
Route::options('widgets/{id}', [WidgetApiController::class, 'preflight']);
Route::post('widgets/{id}/installed', [WidgetApiController::class, 'installed']);
Route::options('widgets/{id}/installed', [WidgetApiController::class, 'preflight']);
