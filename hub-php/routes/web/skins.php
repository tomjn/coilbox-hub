<?php

use App\Domain\Skins\Skins;
use App\Http\Controllers\Skins\SkinAddController;
use App\Http\Controllers\Skins\SkinEditController;
use App\Http\Controllers\Skins\SkinsController;
use Illuminate\Support\Facades\Route;

// The gallery is where skins are listed. Temporary, so this address can still become a page.
Route::get('/skins', fn () => redirect('/gallery?kind='.Skins::KIND));
Route::get('/skins/new', [SkinAddController::class, 'show']);
Route::post('/skins/new', [SkinAddController::class, 'check']);
Route::post('/skins', [SkinAddController::class, 'save']);
Route::get('/skin/{id}', [SkinsController::class, 'show']);
Route::post('/skin/{id}/fetch', [SkinsController::class, 'fetch']);
Route::post('/skin/{id}/report', [SkinsController::class, 'report']);
Route::get('/skin/{id}/edit', [SkinEditController::class, 'edit']);
Route::post('/skin/{id}/image', [SkinEditController::class, 'image']);
Route::post('/skin/{id}/image/remove', [SkinEditController::class, 'removeImage']);
Route::post('/skin/{id}/ownership', [SkinEditController::class, 'requestOwnership']);
