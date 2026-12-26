<?php

use App\Http\Controllers\Skins\SkinApiController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::post('skins', [SkinApiController::class, 'store']);
Route::options('skins', fn () => Api::preflight());
Route::get('skins/{id}', [SkinApiController::class, 'show']);
Route::options('skins/{id}', fn () => Api::preflight());
Route::post('skins/{id}/installed', [SkinApiController::class, 'installed']);
Route::options('skins/{id}/installed', fn () => Api::preflight());
