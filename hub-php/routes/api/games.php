<?php

use App\Http\Controllers\Games\GameApiController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::get('games', [GameApiController::class, 'index']);
Route::post('games/facts', [GameApiController::class, 'facts']);
Route::post('games/branding', [GameApiController::class, 'branding']);
Route::get('games/{shortname}/factions', [GameApiController::class, 'factions']);
Route::get('games/{shortname}/icons', [GameApiController::class, 'icons']);
Route::post('games/{shortname}/downloaded', [GameApiController::class, 'downloaded']);

Route::options('games', fn () => Api::preflight());
Route::options('games/facts', fn () => Api::preflight());
Route::options('games/branding', fn () => Api::preflight());
Route::options('games/{shortname}/factions', fn () => Api::preflight());
Route::options('games/{shortname}/icons', fn () => Api::preflight());
Route::options('games/{shortname}/downloaded', fn () => Api::preflight());
