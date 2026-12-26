<?php

use App\Http\Controllers\Replays\ReplayAnalysisController;
use App\Http\Controllers\Replays\ReplayStatsController;
use App\Http\Controllers\Replays\ReplayTrackController;
use App\Http\Controllers\Replays\ReplayUploadController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::post('replays/uploads', [ReplayUploadController::class, 'store']);
Route::options('replays/uploads', fn () => Api::preflight());
Route::get('replays/{gameId}/uploads/status', [ReplayUploadController::class, 'status']);
Route::options('replays/{gameId}/uploads/status', fn () => Api::preflight());
Route::post('replays/{gameId}/analyses', [ReplayAnalysisController::class, 'store']);
Route::options('replays/{gameId}/analyses', fn () => Api::preflight());
Route::get('replays/{gameId}/tracks', [ReplayTrackController::class, 'index']);
Route::options('replays/{gameId}/tracks', fn () => Api::preflight());
Route::post('replays/{gameId}/tracks/uploads', [ReplayTrackController::class, 'store']);
Route::options('replays/{gameId}/tracks/uploads', fn () => Api::preflight());
Route::post('replays/{gameId}/stats', [ReplayStatsController::class, 'store']);
Route::options('replays/{gameId}/stats', fn () => Api::preflight());
Route::get('replays/{gameId}/stats/{sha256}', [ReplayStatsController::class, 'show']);
Route::options('replays/{gameId}/stats/{sha256}', fn () => Api::preflight());
