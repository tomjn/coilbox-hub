<?php

use App\Http\Controllers\Auth\LocalSignInController;
use Illuminate\Support\Facades\Route;

// Only on a developer's machine (#723). Production runs with APP_ENV=production.
if (app()->environment('local')) {
    Route::post('/auth/local', [LocalSignInController::class, 'signIn']);
}
