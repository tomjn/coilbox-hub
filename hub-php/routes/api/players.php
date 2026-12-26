<?php

use App\Http\Controllers\Replays\PlayerClaimApiController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::post('players/claims', [PlayerClaimApiController::class, 'store']);
Route::options('players/claims', fn () => Api::preflight());
