<?php

use App\Http\Controllers\Mirrors\ArchiveDownloadController;
use App\Http\Controllers\Mirrors\ArchiveSearchController;
use App\Http\Controllers\Mirrors\CatalogueController;
use App\Http\Controllers\Mirrors\HubKeyController;
use App\Http\Controllers\Mirrors\MismatchController;
use App\Http\Controllers\Mirrors\ReportController;
use App\Http\Controllers\Mirrors\UploadController;
use App\Http\Middleware\NoRobots;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::get('catalogue', [CatalogueController::class, 'show']);
Route::get('catalogue.sig', [CatalogueController::class, 'sig']);

Route::options('catalogue', fn () => Api::preflight());
Route::options('catalogue.sig', fn () => Api::preflight());

Route::get('mirrors/hub-key', [HubKeyController::class, 'show']);
Route::options('mirrors/hub-key', fn () => Api::preflight());

Route::post('mirrors/report', [ReportController::class, 'store']);
Route::options('mirrors/report', fn () => Api::preflight());

Route::get('archives/search', [ArchiveSearchController::class, 'search']);
Route::options('archives/search', fn () => Api::preflight());
Route::get('archives/{sha256}/download/{mirrorId}', [ArchiveDownloadController::class, 'download'])->middleware(NoRobots::class);
Route::options('archives/{sha256}/download/{mirrorId}', fn () => Api::preflight());

Route::post('archives/mismatch', [MismatchController::class, 'store']);
Route::options('archives/mismatch', fn () => Api::preflight());

Route::post('uploads', [UploadController::class, 'store']);
Route::get('uploads/{id}', [UploadController::class, 'show']);
Route::options('uploads', fn () => Api::preflight());
Route::options('uploads/{id}', fn () => Api::preflight());
