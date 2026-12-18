<?php

use App\Http\Controllers\FakeUpstreamController;
use Illuminate\Support\Facades\Route;

/*
| Local simulation of OnlyFansAPI's profile endpoint (no session/cookie middleware).
| Registered only when FAKE_UPSTREAM_ENABLED=true.
*/
Route::get('/_upstream/api/profiles/{username}', [FakeUpstreamController::class, 'show'])->name('fake-upstream.profile');
