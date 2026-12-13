<?php

namespace App\Modules\Tax\Application\Services;

use App\Modules\SaaS\Application\Services\TenantEntitlementService;
use App\Modules\Tax\Domain\Models\CalculationRoundingRule;
use App\Modules\Tax\Domain\Models\TaxRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionCalculationPipeline
{
    /**
     * Hitung total transaksi secara matematis dan presisi sesuai standar SalamPOS 2.0
     *
     * @param int $tenantId
     * @param array $items [ ['product_variant_id' => int, 'quantity' => float, 'unit_price' => float, 'discount_amount' => float, 'discount_percent' => float] ]
     * @param float $transactionDiscountPercent
     * @param float $transactionDiscountAmount
     * @param array $additionalCharges [ ['charge_type_id' => int, 'name' => string, 'amount' => float, 'is_taxable' => bool] ]
     * @param int|null $branchId
     * @param string $paymentMethod 'cash', 'card', 'qris', 'transfer'
     * @return array
     */
    public function calculate(
        int $tenantId,
        array $items,
        float $transactionDiscountPercent = 0.0,
        float $transactionDiscountAmount = 0.0,
        array $additionalCharges = [],
        ?int $branchId = null,
        string $paymentMethod = 'cash',
        bool $disableRounding = false
    ): array {
        // 0. Pastikan seluruh produk varian yang dihitung memang milik tenant ini
        $this->assertVariantsBelongToTenant($tenantId, $items);

        $entitlementService = app(TenantEntitlementService::class);
        $hasMultiTaxRules = $entitlementService->hasFeature($tenantId, 'tax.multi_tax_rules');
        $hasCashRounding = !$disableRounding && $entitlementService->hasFeature($tenantId, 'tax.cash_rounding');

        // 1. Ambil Tax Rules aktif tenant/branch (branch-specific / multi-rule hanya jika memiliki tax.multi_tax_rules)
        $taxRule = TaxRule::withoutGlobalScopes()
            ->with('taxRate')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($q) use ($branchId, $hasMultiTaxRules) {
                $q->whereNull('branch_id');
                if ($branchId && $hasMultiTaxRules) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->orderByDesc('priority')
            ->first();

        $taxRatePercent = $taxRule && $taxRule->taxRate ? (float) $taxRule->taxRate->rate : 0.0;
        $isInclusive = $taxRule ? (bool) $taxRule->is_inclusive : false;

        // Sinkronisasi dengan Pengaturan Pajak pada Pengaturan Toko (store_tax_settings)
        $storeTaxRow = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'store_tax_settings')
            ->first();
        $storeTax = ($storeTaxRow && !empty($storeTaxRow->setting_value))
            ? json_decode((string) $storeTaxRow->setting_value, true)
            : null;
        if (is_array($storeTax)) {
            $taxRatePercent = !empty($storeTax['tax_enabled'])
                ? max(0.0, (float) ($storeTax['tax_rate'] ?? 0))
                : 0.0;
            $isInclusive = !empty($storeTax['tax_inclusive']);
        }

        // 2. Evaluasi Baris Produk (Items)
        $calculatedItems = [];
        $rawSubtotal = 0.0;
        $totalItemDiscounts = 0.0;

        foreach ($items as $idx => $item) {
            $qty = max(0.0, (float) ($item['quantity'] ?? 1.0));
            $unitPrice = max(0.0, (float) ($item['unit_price'] ?? 0.0));
            $lineSubtotal = round($qty * $unitPrice, 4);

            // Diskon baris (clamp defensif mencegah diskon negatif menaikkan subtotal)
            $discountPercent = min(100.0, max(0.0, (float) ($item['discount_percent'] ?? 0.0)));
            $lineDiscount = max(0.0, (float) ($item['discount_amount'] ?? 0.0));
            if ($discountPercent > 0) {
                $lineDiscount += round(($lineSubtotal * $discountPercent) / 100, 4);
            }
            $lineDiscount = min($lineSubtotal, $lineDiscount);

            $lineNet = $lineSubtotal - $lineDiscount;

            $rawSubtotal += $lineSubtotal;
            $totalItemDiscounts += $lineDiscount;

            $calculatedItems[] = [
                'index' => $idx,
                'product_variant_id' => $item['product_variant_id'] ?? null,
                'unit_id' => !empty($item['unit_id']) ? (int) $item['unit_id'] : null,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'subtotal' => $lineSubtotal,
                'discount_amount' => $lineDiscount,
                'net_amount' => $lineNet,
                'dpp_amount' => 0.0,
                'tax_amount' => 0.0,
                'total' => $lineNet,
            ];
        }

        // FIN-08: Baca pengaturan kalkulasi tenant dari calculation_settings jika tersedia
        $calcSettings = DB::table('calculation_settings')
            ->where('tenant_id', $tenantId)
            ->first();
        $taxCalcMethod = $calcSettings->tax_calculation_method ?? 'row_level';
        $discountCalcMethod = $calcSettings->discount_calculation_method ?? 'compound';
        $calcTaxAfterDiscount = $calcSettings ? (bool) $calcSettings->calculate_tax_after_discount : true;
        $defaultServiceChargeTaxable = $calcSettings ? (bool) $calcSettings->service_charge_taxable : null;

        // 3. Evaluasi Diskon Transaksi Global
        $afterItemDiscountTotal = max(0.0, $rawSubtotal - $totalItemDiscounts);
        $globalDiscountBase = ($discountCalcMethod === 'cumulative') ? $rawSubtotal : $afterItemDiscountTotal;
        $globalDiscount = $transactionDiscountAmount;
        if ($transactionDiscountPercent > 0) {
            $globalDiscount += round(($globalDiscountBase * $transactionDiscountPercent) / 100, 4);
        }
        $globalDiscount = min($afterItemDiscountTotal, $globalDiscount);
        $totalDiscounts = $totalItemDiscounts + $globalDiscount;

        // 4. Biaya Tambahan (Additional Charges) — FIN-09: utamakan konfigurasi server additional_charge_types
        $totalAdditionalCharges = 0.0;
        $taxableAdditionalCharges = 0.0;
        $chargeTypeIds = array_values(array_unique(array_filter(array_map(
            fn ($c) => !empty($c['charge_type_id']) ? (int) $c['charge_type_id'] : null,
            $additionalCharges
        ))));
        $serverChargeTypes = !empty($chargeTypeIds)
            ? DB::table('additional_charge_types')
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereIn('id', $chargeTypeIds)
                ->pluck('is_taxable', 'id')
                ->toArray()
            : [];

        foreach ($additionalCharges as $charge) {
            if (!is_array($charge)) {
                throw ValidationException::withMessages([
                    'additional_charges' => 'Format biaya tambahan tidak valid.',
                ]);
            }
            $amount = (float) ($charge['amount'] ?? 0.0);
            if ($amount < 0) {
                throw ValidationException::withMessages([
                    'additional_charges' => 'Nominal biaya tambahan tidak boleh bernilai negatif.',
                ]);
            }
            $totalAdditionalCharges += $amount;
            $typeId = !empty($charge['charge_type_id']) ? (int) $charge['charge_type_id'] : null;

            if ($typeId !== null && array_key_exists($typeId, $serverChargeTypes)) {
                $isChargeTaxable = (bool) $serverChargeTypes[$typeId];
            } elseif ($defaultServiceChargeTaxable !== null && !array_key_exists('is_taxable', $charge)) {
                $isChargeTaxable = $defaultServiceChargeTaxable;
            } else {
                $isChargeTaxable = !empty($charge['is_taxable']);
            }

            if ($isChargeTaxable) {
                $taxableAdditionalCharges += $amount;
            }
        }

        // 5. Perhitungan Pajak (DPP & Tax Amount)
        // Alokasikan diskon global proporsional ke tiap item
        $taxRateDecimal = $taxRatePercent / 100;
        $totalDpp = 0.0;
        $totalTax = 0.0;

        foreach ($calculatedItems as &$calcItem) {
            $itemNet = $calcItem['net_amount'];
            $itemShareOfGlobalDiscount = $afterItemDiscountTotal > 0
                ? ($itemNet / $afterItemDiscountTotal) * $globalDiscount
                : 0.0;

            $finalItemNet = max(0.0, $itemNet - $itemShareOfGlobalDiscount);
            $taxBase = $calcTaxAfterDiscount ? $finalItemNet : (float) $calcItem['subtotal'];

            if ($isInclusive && $taxRateDecimal > 0) {
                $itemDpp = round($taxBase / (1 + $taxRateDecimal), 4);
                $itemTax = round($taxBase - $itemDpp, 4);
            } else {
                $itemDpp = $taxBase;
                $itemTax = round($itemDpp * $taxRateDecimal, 4);
            }

            $calcItem['dpp_amount'] = $itemDpp;
            $calcItem['tax_amount'] = $itemTax;
            $calcItem['total'] = $isInclusive ? $finalItemNet : ($finalItemNet + $itemTax);

            $totalDpp += $itemDpp;
            $totalTax += $itemTax;
        }
        unset($calcItem);

        // Bila tax_calculation_method = 'total_level', hitung ulang pajak pada total agregat agar tidak terjadi selisih pembulatan per baris
        if ($taxCalcMethod === 'total_level' && $taxRateDecimal > 0) {
            $aggregateTaxBase = $calcTaxAfterDiscount
                ? max(0.0, $afterItemDiscountTotal - $globalDiscount)
                : $rawSubtotal;
            if ($isInclusive) {
                $totalDpp = round($aggregateTaxBase / (1 + $taxRateDecimal), 4);
                $totalTax = round($aggregateTaxBase - $totalDpp, 4);
            } else {
                $totalDpp = $aggregateTaxBase;
                $totalTax = round($totalDpp * $taxRateDecimal, 4);
            }
        }

        // Tambahkan pajak atas biaya tambahan jika ada
        if ($taxableAdditionalCharges > 0 && $taxRateDecimal > 0) {
            if ($isInclusive) {
                $chargeDpp = round($taxableAdditionalCharges / (1 + $taxRateDecimal), 4);
                $chargeTax = round($taxableAdditionalCharges - $chargeDpp, 4);
            } else {
                $chargeDpp = $taxableAdditionalCharges;
                $chargeTax = round($chargeDpp * $taxRateDecimal, 4);
            }
            $totalDpp += $chargeDpp;
            $totalTax += $chargeTax;
        }

        // 6. Grand Total sebelum pembulatan
        if ($isInclusive) {
            $unroundedGrandTotal = $afterItemDiscountTotal - $globalDiscount + $totalAdditionalCharges;
        } else {
            $unroundedGrandTotal = $afterItemDiscountTotal - $globalDiscount + $totalTax + $totalAdditionalCharges;
        }

        // 7. Aturan Pembulatan (Rounding Rule)
        $roundingRule = CalculationRoundingRule::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($q) use ($branchId) {
                $q->whereNull('branch_id');
                if ($branchId) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->first();

        $roundingAmount = 0.0;
        $finalGrandTotal = $unroundedGrandTotal;

        if ($hasCashRounding) {
            if (is_array($storeTax) && isset($storeTax['rounding_mode']) && (int) $storeTax['rounding_mode'] > 0) {
                $unit = (float) $storeTax['rounding_mode'];
                $direction = $storeTax['rounding_direction'] ?? 'nearest';
                $finalGrandTotal = $direction === 'ceil'
                    ? ceil($unroundedGrandTotal / $unit) * $unit
                    : round($unroundedGrandTotal / $unit) * $unit;
                $roundingAmount = round($finalGrandTotal - $unroundedGrandTotal, 4);
            } elseif ($roundingRule) {
                $isCash = strtolower($paymentMethod) === 'cash';
                $shouldApplyRounding = !$roundingRule->apply_to_cash_only || $isCash;

                if ($shouldApplyRounding && (float) $roundingRule->rounding_unit > 0) {
                    $unit = (float) $roundingRule->rounding_unit;
                    $method = $roundingRule->rounding_method ?? 'nearest';

                    switch ($method) {
                        case 'floor':
                            $finalGrandTotal = floor($unroundedGrandTotal / $unit) * $unit;
                            break;
                        case 'ceil':
                            $finalGrandTotal = ceil($unroundedGrandTotal / $unit) * $unit;
                            break;
                        case 'nearest':
                        default:
                            $finalGrandTotal = round($unroundedGrandTotal / $unit) * $unit;
                            break;
                    }

                    $roundingAmount = round($finalGrandTotal - $unroundedGrandTotal, 4);
                }
            }
        }

        return [
            'subtotal' => round($rawSubtotal, 2),
            'discount_total' => round($totalDiscounts, 2),
            'item_discounts' => round($totalItemDiscounts, 2),
            'transaction_discount' => round($globalDiscount, 2),
            'additional_charges_total' => round($totalAdditionalCharges, 2),
            'dpp_total' => round($totalDpp, 2),
            'tax_total' => round($totalTax, 2),
            'tax_rate_percent' => $taxRatePercent,
            'is_tax_inclusive' => $isInclusive,
            'rounding_amount' => round($roundingAmount, 2),
            'grand_total' => round($finalGrandTotal, 2),
            'items' => $calculatedItems,
        ];
    }

    /**
     * Tolak perhitungan bila ada product_variant_id milik tenant lain,
     * relasi produk tidak valid, atau produk/varian sudah tidak aktif.
     */
    protected function assertVariantsBelongToTenant(int $tenantId, array $items): void
    {
        $variantIds = [];
        foreach ($items as $item) {
            if (!empty($item['product_variant_id'])) {
                $variantIds[] = (int) $item['product_variant_id'];
            }
        }

        if (empty($variantIds)) {
            return;
        }

        $variantIds = array_values(array_unique($variantIds));

        $rows = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.tenant_id', $tenantId)
            ->where('p.tenant_id', $tenantId)
            ->whereIn('pv.id', $variantIds)
            ->select(
                'pv.id',
                'pv.is_active as variant_active',
                'pv.variant_name',
                'p.is_active as product_active',
                'p.product_name'
            )
            ->get();

        if ($rows->count() !== count($variantIds)) {
            throw ValidationException::withMessages([
                'items' => 'Terdapat produk varian yang tidak ditemukan atau bukan milik toko ini.',
            ]);
        }

        foreach ($rows as $row) {
            if (!(bool) $row->product_active || !(bool) $row->variant_active) {
                $label = trim((string) $row->product_name . ($row->variant_name ? " ({$row->variant_name})" : ''));
                throw ValidationException::withMessages([
                    'items' => "Produk \"{$label}\" sudah tidak aktif dan tidak dapat dijual.",
                ]);
            }
        }
    }
}
