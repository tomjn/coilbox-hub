<?php

use App\Http\Controllers\Widgets\WidgetApiController;
use Illuminate\Support\Facades\Route;

Route::get('widgets/{id}', [WidgetApiController::class, 'show']);
Route::options('widgets/{id}', [WidgetApiController::class, 'preflight']);
