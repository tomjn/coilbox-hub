<?php

use App\Http\Controllers\Servers\LobbyServerApiController;
use Illuminate\Support\Facades\Route;

Route::get('lobby-servers', [LobbyServerApiController::class, 'index']);
Route::options('lobby-servers', [LobbyServerApiController::class, 'preflight']);
