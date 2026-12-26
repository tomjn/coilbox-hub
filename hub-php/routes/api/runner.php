<?php

use App\Http\Controllers\Replays\RunnerController;
use App\Support\Api;
use Illuminate\Support\Facades\Route;

Route::post('runner/claims', [RunnerController::class, 'claim']);
Route::options('runner/claims', fn () => Api::preflight());
Route::post('runner/claims/{id}/renew', [RunnerController::class, 'renew']);
Route::options('runner/claims/{id}/renew', fn () => Api::preflight());
Route::post('runner/claims/{id}/done', [RunnerController::class, 'done']);
Route::options('runner/claims/{id}/done', fn () => Api::preflight());
Route::post('runner/claims/{id}/fail', [RunnerController::class, 'fail']);
Route::options('runner/claims/{id}/fail', fn () => Api::preflight());
Route::get('runner/claims/{id}/log', [RunnerController::class, 'log']);
Route::options('runner/claims/{id}/log', fn () => Api::preflight());
Route::post('runner/logins', [RunnerController::class, 'login'])->middleware('throttle:runner-login');
Route::options('runner/logins', fn () => Api::preflight());
Route::post('runner/logins/token', [RunnerController::class, 'token']);
Route::options('runner/logins/token', fn () => Api::preflight());
