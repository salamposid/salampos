<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class ModularMonolithServiceProvider extends ServiceProvider
{
    /**
     * Daftar 11 Module Service Providers Resmi SalamPOS 2.0
     */
    protected array $moduleProviders = [
        \App\Modules\SaaS\Providers\SaaSServiceProvider::class,
        \App\Modules\Catalog\Providers\CatalogServiceProvider::class,
        \App\Modules\Sales\Providers\SalesServiceProvider::class,
        \App\Modules\Inventory\Providers\InventoryServiceProvider::class,
        \App\Modules\Procurement\Providers\ProcurementServiceProvider::class,
        \App\Modules\Finance\Providers\FinanceServiceProvider::class,
        \App\Modules\CRM\Providers\CRMServiceProvider::class,
        \App\Modules\Omnichannel\Providers\OmnichannelServiceProvider::class,
        \App\Modules\Tax\Providers\TaxServiceProvider::class,
        \App\Modules\Reporting\Providers\ReportingServiceProvider::class,
        \App\Modules\Platform\Providers\PlatformServiceProvider::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        foreach ($this->moduleProviders as $provider) {
            $this->app->register($provider);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $crossModuleMigrationPath = database_path('migrations/12_cross_module_fks');
        if (is_dir($crossModuleMigrationPath)) {
            $this->loadMigrationsFrom($crossModuleMigrationPath);
        }
    }
}
