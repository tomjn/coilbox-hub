<?php

use App\Domain\Widgets\Widgets;
use App\Http\Controllers\Widgets\WidgetAddController;
use App\Http\Controllers\Widgets\WidgetEditController;
use App\Http\Controllers\Widgets\WidgetsController;
use Illuminate\Support\Facades\Route;

// The gallery is where widgets are listed. Temporary, so this address can still become a page.
Route::get('/widgets', fn () => redirect('/gallery?kind='.Widgets::KIND));
Route::get('/widgets/new', [WidgetAddController::class, 'show']);
Route::post('/widgets/new', [WidgetAddController::class, 'check']);
Route::post('/widgets', [WidgetAddController::class, 'save']);
Route::get('/widget/{id}', [WidgetsController::class, 'show']);

// Claiming and editing a listing (#713). Each write checks the owner or asks is_moderator() itself.
Route::get('/widget/{id}/edit', [WidgetEditController::class, 'edit']);
Route::post('/widget/{id}/edit', [WidgetEditController::class, 'save']);
Route::post('/widget/{id}/image', [WidgetEditController::class, 'image']);
Route::post('/widget/{id}/image/remove', [WidgetEditController::class, 'removeImage']);
Route::post('/widget/{id}/fetch', [WidgetEditController::class, 'fetch']);
Route::post('/widget/{id}/ownership', [WidgetEditController::class, 'requestOwnership']);
Route::post('/moderation/widgets/decide-ownership', [WidgetEditController::class, 'decideOwnership']);
