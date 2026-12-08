<?php

use App\Http\Controllers\Skins\SkinApiController;
use Illuminate\Support\Facades\Route;

Route::post('skins', [SkinApiController::class, 'store']);
Route::options('skins', [SkinApiController::class, 'preflight']);
Route::get('skins/{id}', [SkinApiController::class, 'show']);
Route::options('skins/{id}', [SkinApiController::class, 'preflight']);
