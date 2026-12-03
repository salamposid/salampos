<?php

namespace App\Modules\CRM\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class CRMServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');

        Route::prefix('api/v1/crm')
            ->middleware('api')
            ->group(__DIR__ . '/../Routes/api.php');

        Route::prefix('api/v2/crm')
            ->middleware('api')
            ->group(__DIR__ . '/../Routes/api.php');
    }
}
