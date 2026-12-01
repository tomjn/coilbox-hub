<?php

use App\Http\Controllers\Servers\ServersController;
use Illuminate\Support\Facades\Route;

Route::get('/servers', [ServersController::class, 'index']);
Route::get('/servers/{slug}', [ServersController::class, 'show']);
