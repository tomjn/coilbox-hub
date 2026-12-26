<?php

use App\Http\Controllers\Engines\EngineApiController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::get('engines', [EngineApiController::class, 'index']);
Route::options('engines', fn () => Api::preflight());
Route::post('engines/downloaded', [EngineApiController::class, 'downloaded']);
Route::options('engines/downloaded', fn () => Api::preflight());
