<?php

use App\Http\Controllers\Maps\MapApiController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::get('maps', [MapApiController::class, 'index']);
Route::post('maps', [MapApiController::class, 'submit']);
Route::post('maps/have', [MapApiController::class, 'have']);
Route::post('maps/lookup', [MapApiController::class, 'lookup']);
Route::get('maps/by-slug/{slug}', [MapApiController::class, 'bySlug']);
Route::post('maps/downloaded', [MapApiController::class, 'downloaded']);
Route::post('maps/download-sources', [MapApiController::class, 'addDownloadSource']);
Route::get('map-packs', [MapApiController::class, 'packs']);

Route::options('maps', fn () => Api::preflight());
Route::options('maps/have', fn () => Api::preflight());
Route::options('maps/lookup', fn () => Api::preflight());
Route::options('maps/by-slug/{slug}', fn () => Api::preflight());
Route::options('maps/downloaded', fn () => Api::preflight());
Route::options('maps/download-sources', fn () => Api::preflight());
Route::options('map-packs', fn () => Api::preflight());
