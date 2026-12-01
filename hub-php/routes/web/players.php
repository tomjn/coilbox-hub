<?php

use App\Http\Controllers\Replays\PlayersController;
use Illuminate\Support\Facades\Route;

Route::get('/players', [PlayersController::class, 'index']);
Route::get('/players/lookup', [PlayersController::class, 'lookup']);
Route::get('/players/{server}/{account}', [PlayersController::class, 'show']);
Route::post('/players/{server}/{account}/claim', [PlayersController::class, 'saveClaim']);
Route::post('/players/{server}/{account}/claim/remove', [PlayersController::class, 'removeClaim']);
