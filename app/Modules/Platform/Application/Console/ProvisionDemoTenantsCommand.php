<?php

namespace App\Modules\Platform\Application\Console;

use App\Modules\Platform\Application\Services\DemoTenantProvisioningService;
use Illuminate\Console\Command;

class ProvisionDemoTenantsCommand extends Command
{
    protected $signature = 'platform:provision-demo-tenants';

    protected $description = 'Provisioning idempoten tiga tenant Platform Demo Environment (Simple, Business, Professional).';

    public function handle(DemoTenantProvisioningService $provisioningService): int
    {
        $results = $provisioningService->provisionAll();

        $this->table(
            ['Action', 'ID', 'Name', 'Slug', 'Code', 'Mode', 'Plan', 'Branch', 'Warehouse'],
            array_map(fn ($r) => [
                $r['action'],
                $r['id'],
                $r['name'],
                $r['slug'],
                $r['business_code'],
                $r['experience_mode'],
                $r['plan_name'] . ' (' . $r['plan_code'] . ')',
                $r['main_branch_id'],
                $r['main_warehouse_id'],
            ], $results)
        );

        $this->info('Provisioning tenant Platform Demo Environment selesai.');

        return self::SUCCESS;
    }
}
