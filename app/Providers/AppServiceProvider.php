<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The artisan console (sirmekus/iwu) has no login in front of it, so the
        // gate must also admit guests. Like Horizon and the log viewer, it is open
        // only in the local environment.
        Gate::define('viewIwu', fn (?User $user = null): bool => $this->app->environment('local'));
    }
}
