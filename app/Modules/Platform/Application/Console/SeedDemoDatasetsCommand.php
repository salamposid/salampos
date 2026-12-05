<?php

namespace App\Modules\Platform\Application\Console;

use App\Modules\Platform\Application\Services\DemoDatasetProvisioningService;
use Illuminate\Console\Command;

class SeedDemoDatasetsCommand extends Command
{
    protected $signature = 'platform:seed-demo-datasets
        {--tenant= : Slug atau ID tenant demo tertentu}
        {--status : Tampilkan status dataset tanpa mengubah data}
        {--reset : Reset dataset tenant demo}
        {--confirm : Konfirmasi eksplisit untuk melakukan reset}';

    protected $description = 'Provisioning, pemeriksaan status, dan reset aman dataset operasional Platform Demo Environment.';

    public function handle(DemoDatasetProvisioningService $service): int
    {
        $tenantFilter = $this->option('tenant') ? (string) $this->option('tenant') : null;

        if ($this->option('status')) {
            $statuses = $service->getDatasetStatus($tenantFilter);
            $this->table(
                ['ID', 'Slug', 'Mode', 'Seeded', 'Version', 'Seeded At', 'Products', 'Sales', 'GRNs'],
                array_map(fn ($s) => [
                    $s['tenant_id'],
                    $s['slug'],
                    $s['experience_mode'],
                    $s['is_seeded'] ? 'yes' : 'no',
                    $s['version'] ?? '-',
                    $s['seeded_at'] ?? '-',
                    $s['counts']['products'],
                    $s['counts']['sales'],
                    $s['counts']['goods_receipts'],
                ], $statuses)
            );
            return self::SUCCESS;
        }

        if ($this->option('reset')) {
            if (!$this->option('confirm')) {
                $this->error('Opsi --reset wajib disertai --confirm untuk mencegah penghapusan tidak sengaja.');
                return self::FAILURE;
            }

            $statuses = $service->getDatasetStatus($tenantFilter);
            foreach ($statuses as $s) {
                $res = $service->resetTenantDataset($s['tenant_id'], true);
                $this->info("Dataset tenant #{$res['tenant_id']} ({$res['slug']}) berhasil direset.");
            }
            return self::SUCCESS;
        }

        $results = $service->seedAll($tenantFilter);
        $this->table(
            ['Action', 'ID', 'Slug', 'Branches', 'Warehouses', 'Products', 'Sales', 'GRNs', 'Transfers', 'Returns'],
            array_map(fn ($r) => [
                $r['action'],
                $r['tenant_id'],
                $r['slug'],
                $r['counts']['branches'],
                $r['counts']['warehouses'],
                $r['counts']['products'],
                $r['counts']['sales'],
                $r['counts']['goods_receipts'],
                $r['counts']['stock_transfers'],
                $r['counts']['sales_returns'],
            ], $results)
        );

        $this->info('Provisioning dataset Platform Demo Environment selesai.');
        return self::SUCCESS;
    }
}
