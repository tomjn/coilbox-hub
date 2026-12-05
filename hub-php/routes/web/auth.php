<?php

use App\Auth\HubSignIn;
use App\Http\Controllers\Auth\AccountController;
use App\Http\Controllers\Auth\AddRunnerController;
use App\Http\Controllers\Auth\MirrorRequestsController;
use App\Http\Controllers\Auth\RunnerKeysController;
use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\UploadsController;
use Illuminate\Support\Facades\Route;

Route::get('/sign-in', [SignInController::class, 'page']);
Route::post('/auth/signin', [SignInController::class, 'start']);
Route::get('/auth/{provider}/callback', [SignInController::class, 'hubCallback'])->whereIn('provider', array_keys(HubSignIn::PROVIDERS));
Route::post('/auth/signout', [SignInController::class, 'signOut']);
Route::post('/auth/link', [AccountController::class, 'link']);

Route::view('/privacy', 'auth.privacy', [
    'title' => 'Privacy',
    'description' => 'What Coilbox Hub keeps about you, why, and how to have it removed.',
]);

Route::get('/account', [AccountController::class, 'show']);
Route::post('/account/rename', [AccountController::class, 'rename']);
Route::post('/account/delete', [AccountController::class, 'delete']);
Route::post('/account/unlink', [AccountController::class, 'unlink']);
Route::post('/account/factor/start', [AccountController::class, 'startEnrolment']);
Route::post('/account/factor/confirm', [AccountController::class, 'confirmEnrolment'])->middleware('throttle:auth-code');
Route::post('/account/factor/remove', [AccountController::class, 'removeFactor']);
Route::post('/account/runner-keys', [RunnerKeysController::class, 'make']);
Route::post('/account/runner-keys/revoke', [RunnerKeysController::class, 'revoke']);
Route::get('/add-runner', [AddRunnerController::class, 'show']);
Route::post('/add-runner', [AddRunnerController::class, 'code'])->middleware('throttle:runner-code');
Route::post('/add-runner/answer', [AddRunnerController::class, 'answer']);
Route::get('/account/uploads', [UploadsController::class, 'show']);
Route::post('/account/uploads/withdraw', [UploadsController::class, 'withdraw']);
Route::get('/account/mirror-requests', [MirrorRequestsController::class, 'show']);
Route::get('/account/verify', [AccountController::class, 'verifyPage']);
Route::post('/account/verify', [AccountController::class, 'verify'])->middleware('throttle:auth-code');
