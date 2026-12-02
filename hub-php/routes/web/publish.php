<?php

use App\Http\Controllers\Publish\EditController;
use App\Http\Controllers\Publish\PublishController;
use Illuminate\Support\Facades\Route;

Route::get('/publish', [PublishController::class, 'show']);
Route::post('/publish', [PublishController::class, 'publish']);
Route::post('/publish/preview', [PublishController::class, 'preview'])->middleware('throttle:publish-preview');

// Games and maps come from Coilbox and widgets from their own form, not from Publish. This page says so.
Route::view('/add', 'publish.add', [
    'title' => 'Add your game, map or widget',
    'description' => 'How a game, map or widget gets onto Coilbox Hub, and how to claim a game you made.',
]);

Route::get('/item/{id}/edit', [EditController::class, 'show']);
Route::post('/item/{id}/edit', [EditController::class, 'save']);
Route::post('/item/{id}/withdraw', [EditController::class, 'withdraw']);
