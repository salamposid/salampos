<?php

namespace App\Core\Tenancy;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantResolver
{
    public function __construct(
        protected TenantContext $context
    ) {}

    /**
     * Resolve tenant from HTTP request (Route parameter {tenant}, Header X-Tenant-ID, or Subdomain)
     */
    public function resolve(Request $request): ?object
    {
        // 1. Cek parameter route {tenant} (rekomendasi standar SalamPOS 2.0)
        $tenantIdentifier = $request->route('tenant');

        // 2. Fallback: Cek Header X-Tenant-ID
        if (!$tenantIdentifier) {
            $tenantIdentifier = $request->header('X-Tenant-ID');
        }

        // 3. Fallback: Cek Subdomain {slug}.salampos.my.id (atau domain dasar)
        if (!$tenantIdentifier) {
            $host = strtolower($request->getHost());
            $parts = explode('.', $host);
            $reserved = config('app.reserved_subdomains', ['www', 'api', 'app', 'console', 'toko']);
            if (count($parts) > 2 && !in_array($parts[0], $reserved, true)) {
                $tenantIdentifier = $parts[0];
            }
        }

        if (!$tenantIdentifier) {
            return null;
        }

        // 3. Cari tenant aktif di database (tabel tenants)
        $tenant = DB::table('tenants')
            ->where(function ($query) use ($tenantIdentifier) {
                if (is_numeric($tenantIdentifier)) {
                    $query->where('id', (int) $tenantIdentifier);
                }
                $query->orWhere('slug', $tenantIdentifier);
            })
            ->where('status', 'active')
            ->first();

        if ($tenant) {
            $this->context->setTenant($tenant);
        }

        return $tenant;
    }
}
