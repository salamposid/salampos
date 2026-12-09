<?php

namespace App\Modules\Finance\Application\Services;

use App\Modules\Finance\Domain\Models\AccountingPeriod;
use App\Modules\Finance\Domain\Models\AccountMapping;
use App\Modules\Finance\Domain\Models\ChartOfAccount;
use App\Modules\Finance\Domain\Models\FinancialAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class StandardCoaService
{
    /**
     * Inisialisasi Chart of Accounts (COA) Standar SAK EMKM dan Pemetaan Akun untuk Tenant
     */
    public function setupStandardAccounts(int $tenantId, ?int $branchId = null): array
    {
        return DB::transaction(function () use ($tenantId, $branchId) {
            $standardAccounts = [
                // Assets (Aktiva Lancar)
                ['code' => '1-1100', 'name' => 'Kas Operasional Toko', 'type' => 'asset', 'balance' => 'debit'],
                ['code' => '1-1200', 'name' => 'Rekening Bank Operasional', 'type' => 'asset', 'balance' => 'debit'],
                ['code' => '1-1300', 'name' => 'Piutang Usaha (AR)', 'type' => 'asset', 'balance' => 'debit'],
                ['code' => '1-1400', 'name' => 'Persediaan Barang Dagang', 'type' => 'asset', 'balance' => 'debit'],
                ['code' => '1-1500', 'name' => 'Klaim / Kredit Pemasok (Supplier Credit Note)', 'type' => 'asset', 'balance' => 'debit'],
                ['code' => '1-1600', 'name' => 'Pajak Dipungut Marketplace (Withheld Tax)', 'type' => 'asset', 'balance' => 'debit'],
                
                // Liabilities (Kewajiban / Utang)
                ['code' => '2-1100', 'name' => 'Utang Usaha / Pemasok (AP)', 'type' => 'liability', 'balance' => 'credit'],
                ['code' => '2-1200', 'name' => 'Utang Pajak PPN', 'type' => 'liability', 'balance' => 'credit'],
                ['code' => '2-1300', 'name' => 'Barang Diterima Belum Difakturkan (GRNI)', 'type' => 'liability', 'balance' => 'credit'],
                ['code' => '2-1400', 'name' => 'Deposit / Store Credit Pelanggan', 'type' => 'liability', 'balance' => 'credit'],
                
                // Equity (Modal)
                ['code' => '3-1100', 'name' => 'Modal Disetor', 'type' => 'equity', 'balance' => 'credit'],
                ['code' => '3-1200', 'name' => 'Laba Ditahan', 'type' => 'equity', 'balance' => 'credit'],
                
                // Revenue (Pendapatan)
                ['code' => '4-1100', 'name' => 'Pendapatan Penjualan Barang', 'type' => 'revenue', 'balance' => 'credit'],
                ['code' => '4-1200', 'name' => 'Retur Penjualan', 'type' => 'revenue', 'balance' => 'debit'],
                ['code' => '4-2100', 'name' => 'Selisih Pembulatan Kasir', 'type' => 'revenue', 'balance' => 'credit'],
                
                // Expenses (Beban & HPP)
                ['code' => '5-1100', 'name' => 'Beban Pokok Penjualan (HPP)', 'type' => 'expense', 'balance' => 'debit'],
                ['code' => '6-1100', 'name' => 'Beban Operasional Toko & Kantor', 'type' => 'expense', 'balance' => 'debit'],
                ['code' => '6-1200', 'name' => 'Beban Komisi & Biaya Marketplace', 'type' => 'expense', 'balance' => 'debit'],
            ];

            $createdCoa = [];
            foreach ($standardAccounts as $acc) {
                $coa = ChartOfAccount::withoutGlobalScopes()->firstOrCreate(
                    [
                        'tenant_id' => $tenantId,
                        'account_code' => $acc['code'],
                    ],
                    [
                        'account_name' => $acc['name'],
                        'type' => $acc['type'],
                        'normal_balance' => $acc['balance'],
                        'is_system' => true,
                        'is_active' => true,
                    ]
                );
                $createdCoa[$acc['code']] = $coa;
            }

            // Pemetaan Akun Otomatis (Account Mappings)
            $mappings = [
                'sales_revenue' => '4-1100',
                'sales_return' => '4-1200',
                'inventory_cogs' => '5-1100',
                'inventory_asset' => '1-1400',
                'tax_payable' => '2-1200',
                'accounts_receivable' => '1-1300',
                'accounts_payable' => '2-1100',
                'supplier_credit_note' => '1-1500',
                'grni' => '2-1300',
                'customer_store_credit' => '2-1400',
                'cash_account' => '1-1100',
                'bank_account' => '1-1200',
                'operational_expense' => '6-1100',
                'marketplace_fee_expense' => '6-1200',
                'marketplace_withheld_tax' => '1-1600',
                'rounding_variance' => '4-2100',
            ];

            foreach ($mappings as $eventType => $code) {
                if (isset($createdCoa[$code])) {
                    AccountMapping::withoutGlobalScopes()->updateOrCreate(
                        [
                            'tenant_id' => $tenantId,
                            'event_type' => $eventType,
                        ],
                        [
                            'account_id' => $createdCoa[$code]->id,
                            'description' => "Pemetaan otomatis {$eventType} ke {$createdCoa[$code]->account_name}",
                        ]
                    );
                }
            }

            // Rekening Keuangan Fisik (Financial Accounts)
            $cashAccount = FinancialAccount::withoutGlobalScopes()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'account_code' => 'KAS-01',
                ],
                [
                    'branch_id' => $branchId,
                    'account_name' => 'Kas Toko Utama',
                    'account_type' => 'cash',
                    'currency_code' => 'IDR',
                    'current_balance' => 0.0,
                    'is_active' => true,
                ]
            );

            $bankAccount = FinancialAccount::withoutGlobalScopes()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'account_code' => 'BANK-BCA',
                ],
                [
                    'branch_id' => $branchId,
                    'account_name' => 'Rekening Operasional BCA',
                    'account_type' => 'bank',
                    'bank_name' => 'Bank Central Asia (BCA)',
                    'account_number' => '1234567890',
                    'currency_code' => 'IDR',
                    'current_balance' => 0.0,
                    'is_active' => true,
                ]
            );

            // Periode Akuntansi Aktif
            $now = Carbon::now();
            $periodName = $now->format('Y-m');
            $period = AccountingPeriod::withoutGlobalScopes()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'period_name' => $periodName,
                ],
                [
                    'start_date' => $now->copy()->startOfMonth()->toDateString(),
                    'end_date' => $now->copy()->endOfMonth()->toDateString(),
                    'status' => 'open',
                ]
            );

            return [
                'coa' => $createdCoa,
                'financial_accounts' => [
                    'cash' => $cashAccount,
                    'bank' => $bankAccount,
                ],
                'period' => $period,
            ];
        });
    }
}
