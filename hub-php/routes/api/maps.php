<?php

use App\Http\Controllers\Maps\MapApiController;
use Illuminate\Support\Facades\Route;

Route::get('maps', [MapApiController::class, 'index']);
Route::post('maps', [MapApiController::class, 'submit']);
Route::post('maps/have', [MapApiController::class, 'have']);
Route::post('maps/lookup', [MapApiController::class, 'lookup']);
Route::get('maps/by-slug/{slug}', [MapApiController::class, 'bySlug']);
Route::post('maps/downloaded', [MapApiController::class, 'downloaded']);
Route::post('maps/download-sources', [MapApiController::class, 'addDownloadSource']);
Route::get('map-packs', [MapApiController::class, 'packs']);

Route::options('maps', [MapApiController::class, 'preflight']);
Route::options('maps/have', [MapApiController::class, 'preflight']);
Route::options('maps/lookup', [MapApiController::class, 'preflight']);
Route::options('maps/by-slug/{slug}', [MapApiController::class, 'preflight']);
Route::options('maps/downloaded', [MapApiController::class, 'preflight']);
Route::options('maps/download-sources', [MapApiController::class, 'preflight']);
Route::options('map-packs', [MapApiController::class, 'preflight']);
