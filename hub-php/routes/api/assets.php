<?php

use App\Http\Controllers\Assets\AssetApiController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::post('/assets/pictures', [AssetApiController::class, 'pictures']);
Route::options('/assets/pictures', fn () => Api::preflight());

Route::post('/assets/have', [AssetApiController::class, 'have']);
Route::options('/assets/have', fn () => Api::preflight());

Route::post('/assets/upload', [AssetApiController::class, 'upload']);
Route::options('/assets/upload', fn () => Api::preflight());
