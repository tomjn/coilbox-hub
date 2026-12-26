<?php

use App\Http\Controllers\Links\LinkCardController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

// Preview cards for links posted in Coilbox chat (#654).
Route::get('links/card', [LinkCardController::class, 'card'])->middleware('throttle:link-card');
Route::get('links/image', [LinkCardController::class, 'image'])->middleware('throttle:link-image');

Route::options('links/card', fn () => Api::preflight());
Route::options('links/image', fn () => Api::preflight());
