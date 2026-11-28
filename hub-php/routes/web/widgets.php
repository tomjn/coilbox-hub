<?php

use App\Http\Controllers\Widgets\WidgetsController;
use Illuminate\Support\Facades\Route;

Route::get('/widget/{id}', [WidgetsController::class, 'show']);
