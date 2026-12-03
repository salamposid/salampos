<?php

namespace App\Modules\Inventory\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');

        Route::prefix('api/v1/inventory')
            ->middleware('api')
            ->group(__DIR__ . '/../Routes/api.php');

        Route::prefix('api/v2/inventory')
            ->middleware('api')
            ->group(__DIR__ . '/../Routes/api.php');
    }
}
