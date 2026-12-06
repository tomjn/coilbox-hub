<?php

use App\Http\Controllers\Replays\RunnerController;
use Illuminate\Support\Facades\Route;

Route::post('runner/claims', [RunnerController::class, 'claim']);
Route::options('runner/claims', [RunnerController::class, 'preflight']);
Route::post('runner/claims/{id}/renew', [RunnerController::class, 'renew']);
Route::options('runner/claims/{id}/renew', [RunnerController::class, 'preflight']);
Route::post('runner/claims/{id}/done', [RunnerController::class, 'done']);
Route::options('runner/claims/{id}/done', [RunnerController::class, 'preflight']);
Route::post('runner/claims/{id}/fail', [RunnerController::class, 'fail']);
Route::options('runner/claims/{id}/fail', [RunnerController::class, 'preflight']);
Route::get('runner/claims/{id}/log', [RunnerController::class, 'log']);
Route::options('runner/claims/{id}/log', [RunnerController::class, 'preflight']);
Route::post('runner/logins', [RunnerController::class, 'login'])->middleware('throttle:runner-login');
Route::options('runner/logins', [RunnerController::class, 'preflight']);
Route::post('runner/logins/token', [RunnerController::class, 'token']);
Route::options('runner/logins/token', [RunnerController::class, 'preflight']);
