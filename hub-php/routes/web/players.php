<?php

use App\Http\Controllers\Replays\PlayersController;
use Illuminate\Support\Facades\Route;

Route::get('/players', [PlayersController::class, 'index']);
Route::get('/players/lookup', [PlayersController::class, 'lookup']);
Route::get('/players/{server}/{account}', [PlayersController::class, 'show']);
