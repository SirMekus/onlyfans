<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ProfileController::class, 'index'])->name('profiles.index');
Route::get('/profiles/{profile:username}', [ProfileController::class, 'show'])->name('profiles.show');
