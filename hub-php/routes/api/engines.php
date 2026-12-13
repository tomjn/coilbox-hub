<?php

use App\Http\Controllers\Engines\EngineApiController;
use Illuminate\Support\Facades\Route;

Route::get('engines', [EngineApiController::class, 'index']);
Route::options('engines', [EngineApiController::class, 'preflight']);
Route::post('engines/downloaded', [EngineApiController::class, 'downloaded']);
Route::options('engines/downloaded', [EngineApiController::class, 'preflight']);
