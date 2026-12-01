<?php

use App\Http\Controllers\Replays\PlayerClaimApiController;
use Illuminate\Support\Facades\Route;

Route::post('players/claims', [PlayerClaimApiController::class, 'store']);
Route::options('players/claims', [PlayerClaimApiController::class, 'preflight']);
