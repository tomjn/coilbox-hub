<?php

use App\Http\Controllers\Widgets\WidgetAddController;
use App\Http\Controllers\Widgets\WidgetsController;
use Illuminate\Support\Facades\Route;

Route::get('/widgets/new', [WidgetAddController::class, 'show']);
Route::post('/widgets/new', [WidgetAddController::class, 'check']);
Route::post('/widgets', [WidgetAddController::class, 'save']);
Route::get('/widget/{id}', [WidgetsController::class, 'show']);
