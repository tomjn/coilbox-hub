<?php

use App\Http\Controllers\Engines\EnginesController;
use App\Http\Middleware\NoRobots;
use Illuminate\Support\Facades\Route;

Route::get('/engines', [EnginesController::class, 'index']);
Route::get('/engines/{version}/{platform}', [EnginesController::class, 'show']);
Route::get('/engines/{version}/{platform}/download/{n}', [EnginesController::class, 'download'])->whereNumber('n')->middleware(NoRobots::class);
Route::post('/engines/{version}/{platform}/note', [EnginesController::class, 'note']);
Route::post('/engines/{version}/{platform}/withdraw', [EnginesController::class, 'withdraw']);
