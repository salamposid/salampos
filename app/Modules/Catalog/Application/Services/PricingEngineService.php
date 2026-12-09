<?php

namespace App\Modules\Catalog\Application\Services;

use App\Core\Api\ApiResponse;
use App\Modules\Catalog\Domain\Models\PriceListItem;
use App\Modules\Catalog\Domain\Models\ProductVariant;
use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PricingEngineService
{
    /**
     * Evaluasi harga jual produk berdasarkan 7-Tier Hierarki Prioritas Resmi SalamPOS 2.0
     *
     * @param int $tenantId
     * @param int $productVariantId
     * @param float $quantity
     * @param int|null $unitId
     * @param int|null $branchId
     * @param int|null $customerId
     * @param int|null $customerGroupId
     * @param int|null $salesChannelId
     * @return array{
     *   unit_price: float,
     *   evaluated_tier: string,
     *   price_list_id: int|null,
     *   price_list_name: string|null,
     *   min_quantity: float,
     *   max_quantity: float|null
     * }
     */
    public function resolvePrice(
        int $tenantId,
        int $productVariantId,
        float $quantity = 1.0,
        ?int $unitId = null,
        ?int $branchId = null,
        ?int $customerId = null,
        ?int $customerGroupId = null,
        ?int $salesChannelId = null
    ): array {
        $variant = ProductVariant::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $productVariantId)
            ->first();

        $entitlements = app(TenantEntitlementService::class);

        // Enforce catalog.multi_unit when requesting a non-base unit
        if ($unitId !== null && $variant && $variant->base_unit_id && (int) $unitId !== (int) $variant->base_unit_id) {
            if (!$entitlements->hasFeature($tenantId, 'catalog.multi_unit')) {
                throw new HttpResponseException(ApiResponse::error(
                    title: 'Fitur Multi-Satuan Tidak Tersedia',
                    message: 'Penggunaan satuan selain satuan dasar produk memerlukan fitur Multi-Unit pada paket Anda.',
                    statusCode: Response::HTTP_FORBIDDEN,
                    errorCode: 'FEATURE_NOT_AVAILABLE',
                    errors: ['feature_keys' => ['catalog.multi_unit']]
                ));
            }
        }

        // Jika unitId tidak diberikan, gunakan base_unit_id dari varian
        if (!$unitId) {
            $unitId = $variant ? $variant->base_unit_id : null;
        }

        // Enforce catalog.tiered_pricing: without it, ignore min_quantity > 1, customer-specific, and customer group tiers
        $hasTieredPricing = $entitlements->hasFeature($tenantId, 'catalog.tiered_pricing');
        $effectiveQuantity = $hasTieredPricing ? $quantity : 1.0;
        $effectiveCustomerId = $hasTieredPricing ? $customerId : null;
        $effectiveCustomerGroupId = $hasTieredPricing ? $customerGroupId : null;

        if ($effectiveCustomerId && !$effectiveCustomerGroupId) {
            $effectiveCustomerGroupId = DB::table('customer_group_assignments')
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $effectiveCustomerId)
                ->value('customer_group_id');
            $effectiveCustomerGroupId = $effectiveCustomerGroupId ? (int) $effectiveCustomerGroupId : null;
        }

        // Enforce catalog.branch_pricing for Tier 6 (Branch Specific)
        $hasBranchPricing = $entitlements->hasFeature($tenantId, 'catalog.branch_pricing');
        $effectiveBranchId = $hasBranchPricing ? $branchId : null;

        // Definisi 7 Tingkat Hirarki Prioritas Evaluasi
        $tierScenarios = [
            'Tier 1 (Customer + Channel)' => function () use ($effectiveCustomerId, $salesChannelId) {
                return $effectiveCustomerId && $salesChannelId ? [
                    'customer_id' => $effectiveCustomerId,
                    'sales_channel_id' => $salesChannelId,
                ] : null;
            },
            'Tier 2 (Customer Specific)' => function () use ($effectiveCustomerId) {
                return $effectiveCustomerId ? [
                    'customer_id' => $effectiveCustomerId,
                    'sales_channel_id' => null,
                ] : null;
            },
            'Tier 3 (Customer Group + Channel)' => function () use ($effectiveCustomerGroupId, $salesChannelId) {
                return $effectiveCustomerGroupId && $salesChannelId ? [
                    'customer_group_id' => $effectiveCustomerGroupId,
                    'sales_channel_id' => $salesChannelId,
                ] : null;
            },
            'Tier 4 (Customer Group)' => function () use ($effectiveCustomerGroupId) {
                return $effectiveCustomerGroupId ? [
                    'customer_group_id' => $effectiveCustomerGroupId,
                    'sales_channel_id' => null,
                ] : null;
            },
            'Tier 5 (Sales Channel)' => function () use ($salesChannelId) {
                return $salesChannelId ? [
                    'sales_channel_id' => $salesChannelId,
                    'customer_id' => null,
                    'customer_group_id' => null,
                ] : null;
            },
            'Tier 6 (Branch Specific)' => function () use ($effectiveBranchId) {
                return $effectiveBranchId ? [
                    'branch_id' => $effectiveBranchId,
                    'customer_id' => null,
                    'customer_group_id' => null,
                    'sales_channel_id' => null,
                ] : null;
            },
            'Tier 7 (Default Tenant Price List)' => function () {
                return [
                    'branch_id' => null,
                    'customer_id' => null,
                    'customer_group_id' => null,
                    'sales_channel_id' => null,
                ];
            },
        ];

        foreach ($tierScenarios as $tierName => $scenarioResolver) {
            $filters = $scenarioResolver();
            if ($filters === null) {
                continue;
            }

            $priceItem = $this->queryPriceItem($tenantId, $productVariantId, $unitId, $effectiveQuantity, $filters);
            if ($priceItem) {
                return [
                    'unit_price' => (float) $priceItem->unit_price,
                    'evaluated_tier' => $tierName,
                    'price_list_id' => (int) $priceItem->price_list_id,
                    'price_list_name' => $priceItem->price_list_name,
                    'min_quantity' => (float) $priceItem->min_quantity,
                    'max_quantity' => $priceItem->max_quantity !== null ? (float) $priceItem->max_quantity : null,
                ];
            }
        }

        // Fallback hanya dari price_list umum (yang tidak diikat ke customer/group/branch khusus) (CRM-06 & Phase 4)
        $now = now();
        $restrictedPriceListIds = DB::table('price_list_assignments')
            ->where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->whereNotNull('customer_id')
                    ->orWhereNotNull('customer_group_id')
                    ->orWhereNotNull('branch_id')
                    ->orWhereNotNull('sales_channel_id');
            })
            ->pluck('price_list_id')
            ->all();

        $fallbackItem = DB::table('price_list_items')
            ->join('price_lists', 'price_list_items.price_list_id', '=', 'price_lists.id')
            ->where('price_list_items.tenant_id', $tenantId)
            ->where('price_list_items.product_variant_id', $productVariantId)
            ->where('price_lists.is_active', true)
            ->when(!empty($restrictedPriceListIds), fn ($q) => $q->whereNotIn('price_lists.id', $restrictedPriceListIds))
            ->where(function ($q) use ($now) {
                $q->whereNull('price_list_items.valid_from')
                    ->orWhere('price_list_items.valid_from', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('price_list_items.valid_until')
                    ->orWhere('price_list_items.valid_until', '>=', $now);
            })
            ->when($unitId, fn($q) => $q->where('price_list_items.unit_id', $unitId))
            ->where('price_list_items.min_quantity', '<=', $effectiveQuantity)
            ->where(function ($q) use ($effectiveQuantity) {
                $q->whereNull('price_list_items.max_quantity')
                    ->orWhere('price_list_items.max_quantity', '>=', $effectiveQuantity);
            })
            ->select('price_list_items.*', 'price_lists.name as price_list_name')
            ->orderBy('price_list_items.min_quantity', 'desc')
            ->first();

        if ($fallbackItem) {
            return [
                'unit_price' => (float) $fallbackItem->unit_price,
                'evaluated_tier' => 'Fallback (Direct Price List Item)',
                'price_list_id' => (int) $fallbackItem->price_list_id,
                'price_list_name' => $fallbackItem->price_list_name,
                'min_quantity' => (float) $fallbackItem->min_quantity,
                'max_quantity' => $fallbackItem->max_quantity !== null ? (float) $fallbackItem->max_quantity : null,
            ];
        }

        return [
            'unit_price' => 0.0,
            'evaluated_tier' => 'None (Price Not Found)',
            'price_list_id' => null,
            'price_list_name' => null,
            'min_quantity' => 1.0,
            'max_quantity' => null,
        ];
    }

    /**
     * Query pencarian price_list_item berdasarkan assignment
     */
    protected function queryPriceItem(int $tenantId, int $productVariantId, ?int $unitId, float $quantity, array $filters): ?object
    {
        $query = DB::table('price_list_assignments')
            ->join('price_lists', 'price_list_assignments.price_list_id', '=', 'price_lists.id')
            ->join('price_list_items', 'price_lists.id', '=', 'price_list_items.price_list_id')
            ->where('price_list_assignments.tenant_id', $tenantId)
            ->where('price_lists.is_active', true)
            ->where('price_list_items.product_variant_id', $productVariantId);

        if ($unitId) {
            $query->where('price_list_items.unit_id', $unitId);
        }

        // Terapkan filter assignment
        foreach ($filters as $col => $val) {
            if ($val === null) {
                $query->whereNull("price_list_assignments.{$col}");
            } else {
                $query->where("price_list_assignments.{$col}", $val);
            }
        }

        // Evaluasi kuantitas bertingkat (Tiered Pricing)
        $query->where('price_list_items.min_quantity', '<=', $quantity)
            ->where(function ($q) use ($quantity) {
                $q->whereNull('price_list_items.max_quantity')
                    ->orWhere('price_list_items.max_quantity', '>=', $quantity);
            });

        // Tanggal masa berlaku
        $now = now();
        $query->where(function ($q) use ($now) {
            $q->whereNull('price_list_items.valid_from')
                ->orWhere('price_list_items.valid_from', '<=', $now);
        })->where(function ($q) use ($now) {
            $q->whereNull('price_list_items.valid_until')
                ->orWhere('price_list_items.valid_until', '>=', $now);
        });

        return $query->select(
            'price_list_items.*',
            'price_lists.name as price_list_name',
            'price_list_assignments.priority'
        )
        ->orderByDesc('price_list_assignments.priority')
        ->orderByDesc('price_list_items.min_quantity')
        ->first();
    }
}
