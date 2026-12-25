<?php

namespace App\Providers;

use App\Support\DiscoveredServers;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Keep the LAN registry across native events in this runtime.
        $this->app->singleton(DiscoveredServers::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
