<?php

use App\Http\Controllers\Servers\ServerEditController;
use App\Http\Controllers\Servers\ServersController;
use Illuminate\Support\Facades\Route;

Route::get('/servers', [ServersController::class, 'index']);
Route::get('/servers/{slug}', [ServersController::class, 'show']);
Route::post('/servers/{slug}/ownership', [ServerEditController::class, 'requestOwnership']);
Route::get('/servers/{slug}/edit', [ServerEditController::class, 'edit']);
Route::post('/servers/{slug}/edit', [ServerEditController::class, 'save']);
Route::post('/servers/{slug}/image', [ServerEditController::class, 'uploadPicture']);
Route::post('/servers/{slug}/image/remove', [ServerEditController::class, 'removePicture']);
