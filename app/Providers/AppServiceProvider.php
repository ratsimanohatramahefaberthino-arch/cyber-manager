<?php

namespace App\Providers;

use App\Services\MikroTikService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Fabrique dynamique liée à la BDD : jamais de singleton figé ni de config('mikrotik') vide.
        $this->app->bind(MikroTikService::class, function () {
            return MikroTikService::depuisBase();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}