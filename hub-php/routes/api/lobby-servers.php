<?php

use App\Http\Controllers\Servers\LobbyServerApiController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::get('lobby-servers', [LobbyServerApiController::class, 'index']);
Route::options('lobby-servers', fn () => Api::preflight());
