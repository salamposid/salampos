<?php

namespace App\Modules\Platform\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                \App\Core\Outbox\Console\DispatchOutboxEventsCommand::class,
                \App\Modules\Platform\Application\Console\RunPlatformBackupCommand::class,
                \App\Modules\Platform\Application\Console\ProvisionDemoTenantsCommand::class,
                \App\Modules\Platform\Application\Console\SeedDemoDatasetsCommand::class,
            ]);
        }

        Route::prefix('api/v1/platform')
            ->middleware('api')
            ->group(__DIR__ . '/../Routes/api.php');

        Route::prefix('api/v2/platform')
            ->middleware('api')
            ->group(__DIR__ . '/../Routes/api.php');
    }
}
