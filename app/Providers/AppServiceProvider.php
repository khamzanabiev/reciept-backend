<?php

namespace App\Providers;

use App\Services\Pos\Pos;
use App\Services\Pos\PosDb;
use App\Services\Pos\PosDelivery;
use App\Services\Pos\PosRefs;
use App\Services\Pos\PosSeed;
use App\Services\Pos\PosStock;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        foreach ([PosDb::class, Pos::class, PosStock::class, PosDelivery::class, PosRefs::class, PosSeed::class] as $service) {
            $this->app->scoped($service);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
