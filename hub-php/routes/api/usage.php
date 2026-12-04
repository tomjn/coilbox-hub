<?php

use App\Http\Controllers\Usage\UsageApiController;
use Illuminate\Support\Facades\Route;

Route::post('usage', [UsageApiController::class, 'store'])->middleware('throttle:usage');

Route::options('usage', [UsageApiController::class, 'preflight']);
