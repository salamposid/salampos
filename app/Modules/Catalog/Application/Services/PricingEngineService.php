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

    /**
     * Resolusi harga batch (O(1) query count) untuk banyak varian & satuan sekaligus.
     * Mempertahankan 100% hirarki 7 tier + isolasi fallback generik dari resolvePrice().
     *
     * @param array<int, array{product_variant_id: int, unit_id?: int|null}> $pairs
     * @return array<string, array{unit_price: float, evaluated_tier: string, price_list_id: int|null, price_list_name: string|null, min_quantity: float, max_quantity: float|null}>
     */
    public function resolvePricesBatch(
        int $tenantId,
        array $pairs,
        ?int $branchId = null,
        ?int $customerId = null,
        ?int $salesChannelId = null,
        float $quantity = 1.0
    ): array {
        if (empty($pairs)) {
            return [];
        }

        $variantIds = array_values(array_unique(array_map(fn ($p) => (int) $p['product_variant_id'], $pairs)));

        $entitlements = app(\App\Modules\SaaS\Application\Services\TenantEntitlementService::class);
        $details = $entitlements->getEntitlementDetails($tenantId);
        $featuresMap = $details['features'] ?? [];
        $hasMultiUnit = !empty($featuresMap['catalog.multi_unit']['enabled']);
        $hasTieredPricing = !empty($featuresMap['catalog.tiered_pricing']['enabled']);
        $hasBranchPricing = !empty($featuresMap['catalog.branch_pricing']['enabled']);

        $effectiveQuantity = $hasTieredPricing ? $quantity : 1.0;
        $effectiveCustomerId = $hasTieredPricing ? $customerId : null;
        $effectiveBranchId = $hasBranchPricing ? $branchId : null;

        $baseUnitMap = DB::table('product_variants')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $variantIds)
            ->pluck('base_unit_id', 'id')
            ->all();

        $effectiveCustomerGroupId = null;
        if ($effectiveCustomerId) {
            $gid = DB::table('customer_group_assignments')
                ->where('tenant_id', $tenantId)
                ->where('customer_id', $effectiveCustomerId)
                ->value('customer_group_id');
            $effectiveCustomerGroupId = $gid ? (int) $gid : null;
        }

        $now = now();

        // Bulk Query 1: Semua assignment items untuk tenant & varian terkait
        $assignedRows = DB::table('price_list_assignments as pla')
            ->join('price_lists as pl', 'pla.price_list_id', '=', 'pl.id')
            ->join('price_list_items as pli', 'pl.id', '=', 'pli.price_list_id')
            ->where('pla.tenant_id', $tenantId)
            ->where('pl.is_active', true)
            ->whereIn('pli.product_variant_id', $variantIds)
            ->where('pli.min_quantity', '<=', $effectiveQuantity)
            ->where(function ($q) use ($effectiveQuantity) {
                $q->whereNull('pli.max_quantity')
                    ->orWhere('pli.max_quantity', '>=', $effectiveQuantity);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('pli.valid_from')
                    ->orWhere('pli.valid_from', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('pli.valid_until')
                    ->orWhere('pli.valid_until', '>=', $now);
            })
            ->select(
                'pli.*',
                'pl.name as price_list_name',
                'pla.priority',
                'pla.customer_id as assign_customer_id',
                'pla.customer_group_id as assign_customer_group_id',
                'pla.branch_id as assign_branch_id',
                'pla.sales_channel_id as assign_sales_channel_id'
            )
            ->orderByDesc('pla.priority')
            ->orderByDesc('pli.min_quantity')
            ->get()
            ->groupBy('product_variant_id');

        // Bulk Query 2: Daftar price_list_id yang terikat customer/group/branch/channel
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

        // Bulk Query 3: Semua fallback items generik
        $fallbackRows = DB::table('price_list_items as pli')
            ->join('price_lists as pl', 'pli.price_list_id', '=', 'pl.id')
            ->where('pli.tenant_id', $tenantId)
            ->whereIn('pli.product_variant_id', $variantIds)
            ->where('pl.is_active', true)
            ->when(!empty($restrictedPriceListIds), fn ($q) => $q->whereNotIn('pl.id', $restrictedPriceListIds))
            ->where('pli.min_quantity', '<=', $effectiveQuantity)
            ->where(function ($q) use ($effectiveQuantity) {
                $q->whereNull('pli.max_quantity')
                    ->orWhere('pli.max_quantity', '>=', $effectiveQuantity);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('pli.valid_from')
                    ->orWhere('pli.valid_from', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('pli.valid_until')
                    ->orWhere('pli.valid_until', '>=', $now);
            })
            ->select('pli.*', 'pl.name as price_list_name')
            ->orderByDesc('pli.min_quantity')
            ->get()
            ->groupBy('product_variant_id');

        $tierScenarios = [];
        if ($effectiveCustomerId && $salesChannelId) {
            $tierScenarios['Tier 1 (Customer + Channel)'] = ['customer_id' => $effectiveCustomerId, 'sales_channel_id' => $salesChannelId];
        }
        if ($effectiveCustomerId) {
            $tierScenarios['Tier 2 (Customer Specific)'] = ['customer_id' => $effectiveCustomerId, 'sales_channel_id' => null];
        }
        if ($effectiveCustomerGroupId && $salesChannelId) {
            $tierScenarios['Tier 3 (Customer Group + Channel)'] = ['customer_group_id' => $effectiveCustomerGroupId, 'sales_channel_id' => $salesChannelId];
        }
        if ($effectiveCustomerGroupId) {
            $tierScenarios['Tier 4 (Customer Group)'] = ['customer_group_id' => $effectiveCustomerGroupId, 'sales_channel_id' => null];
        }
        if ($salesChannelId) {
            $tierScenarios['Tier 5 (Sales Channel)'] = ['sales_channel_id' => $salesChannelId, 'customer_id' => null, 'customer_group_id' => null];
        }
        if ($effectiveBranchId) {
            $tierScenarios['Tier 6 (Branch Specific)'] = ['branch_id' => $effectiveBranchId, 'customer_id' => null, 'customer_group_id' => null, 'sales_channel_id' => null];
        }
        $tierScenarios['Tier 7 (Default Tenant Price List)'] = ['branch_id' => null, 'customer_id' => null, 'customer_group_id' => null, 'sales_channel_id' => null];

        $results = [];

        foreach ($pairs as $pair) {
            $variantId = (int) $pair['product_variant_id'];
            $requestedUnitId = isset($pair['unit_id']) && $pair['unit_id'] !== null ? (int) $pair['unit_id'] : null;
            $baseUnitId = isset($baseUnitMap[$variantId]) ? (int) $baseUnitMap[$variantId] : null;
            $effectiveUnitId = $hasMultiUnit ? ($requestedUnitId ?? $baseUnitId) : $baseUnitId;

            $cacheKey = "{$variantId}:" . ($effectiveUnitId ?? 0);
            if (isset($results[$cacheKey])) {
                continue;
            }

            $variantAssigned = $assignedRows->get($variantId, collect());
            $matched = null;
            $matchedTier = null;

            foreach ($tierScenarios as $tierName => $filters) {
                $found = $variantAssigned->first(function ($row) use ($effectiveUnitId, $filters) {
                    if ($effectiveUnitId && (int) $row->unit_id !== $effectiveUnitId) {
                        return false;
                    }
                    foreach ($filters as $col => $val) {
                        $rowVal = $row->{"assign_{$col}"} ?? null;
                        if ($val === null) {
                            if ($rowVal !== null) {
                                return false;
                            }
                        } elseif ((int) $rowVal !== (int) $val) {
                            return false;
                        }
                    }
                    return true;
                });

                if ($found) {
                    $matched = $found;
                    $matchedTier = $tierName;
                    break;
                }
            }

            if ($matched) {
                $results[$cacheKey] = [
                    'unit_price' => (float) $matched->unit_price,
                    'evaluated_tier' => $matchedTier,
                    'price_list_id' => (int) $matched->price_list_id,
                    'price_list_name' => $matched->price_list_name,
                    'min_quantity' => (float) $matched->min_quantity,
                    'max_quantity' => $matched->max_quantity !== null ? (float) $matched->max_quantity : null,
                ];
                continue;
            }

            $variantFallback = $fallbackRows->get($variantId, collect());
            $fb = $variantFallback->first(function ($row) use ($effectiveUnitId) {
                return !$effectiveUnitId || (int) $row->unit_id === $effectiveUnitId;
            });

            if ($fb) {
                $results[$cacheKey] = [
                    'unit_price' => (float) $fb->unit_price,
                    'evaluated_tier' => 'Fallback (Direct Price List Item)',
                    'price_list_id' => (int) $fb->price_list_id,
                    'price_list_name' => $fb->price_list_name,
                    'min_quantity' => (float) $fb->min_quantity,
                    'max_quantity' => $fb->max_quantity !== null ? (float) $fb->max_quantity : null,
                ];
                continue;
            }

            $results[$cacheKey] = [
                'unit_price' => 0.0,
                'evaluated_tier' => 'None (Price Not Found)',
                'price_list_id' => null,
                'price_list_name' => null,
                'min_quantity' => 1.0,
                'max_quantity' => null,
            ];
        }

        return $results;
    }
}
