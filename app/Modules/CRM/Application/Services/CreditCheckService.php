<?php

namespace App\Modules\CRM\Application\Services;

use App\Modules\CRM\Domain\Models\Customer;
use App\Modules\CRM\Domain\Models\CustomerCreditProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreditCheckService
{
    /**
     * Periksa kelayakan kredit / penjualan tempo pelanggan
     *
     * @param int $tenantId
     * @param int|null $customerId
     * @param float $transactionAmount
     * @return array{
     *   allowed: boolean,
     *   credit_limit: float,
     *   current_receivable: float,
     *   available_credit: float,
     *   overdue_count: int,
     *   requires_supervisor_approval: boolean,
     *   reason: string|null
     * }
     */
    public function evaluateCredit(int $tenantId, ?int $customerId, float $transactionAmount): array
    {
        // 1. Validasi Mutlak: Penjualan tempo DILARANG untuk Pelanggan Umum atau tanpa customer_id
        if (!$customerId) {
            throw ValidationException::withMessages([
                'customer_id' => 'Penjualan kredit/tempo wajib memilih pelanggan terdaftar dengan identitas valid.',
            ]);
        }

        $customer = Customer::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $customerId)
            ->first();

        if (!$customer) {
            throw ValidationException::withMessages([
                'customer_id' => 'Data pelanggan tidak ditemukan pada tenant ini.',
            ]);
        }

        if ($customer->is_general_guest) {
            throw ValidationException::withMessages([
                'customer_id' => 'Penjualan tempo dilarang keras menggunakan akun Pelanggan Umum (Guest).',
            ]);
        }

        // 2. Ambil profil kredit
        $creditProfile = CustomerCreditProfile::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->first();

        $creditLimit = $creditProfile ? (float) $creditProfile->credit_limit : 0.0;
        $allowOverdue = $creditProfile ? (bool) $creditProfile->allow_overdue_sales : false;
        $profileStatus = $creditProfile ? $creditProfile->status : 'active';

        // Cek aturan global kredit & tempo pada tenant_settings
        $minTempoTransaction = 0.0;
        $maxUnpaidInvoices = 0;
        $overdueGraceDays = 0;
        $resellerOnlyTempo = false;

        $settingsRow = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', 'crm_loyalty_settings')
            ->first();
        if ($settingsRow && !empty($settingsRow->setting_value)) {
            $decoded = json_decode((string) $settingsRow->setting_value, true);
            if (is_array($decoded)) {
                if (!empty($decoded['blockOverdueCredit'])) {
                    $allowOverdue = false;
                }
                $minTempoTransaction = (float) ($decoded['minTempoTransaction'] ?? 0);
                $maxUnpaidInvoices = (int) ($decoded['maxUnpaidInvoices'] ?? 0);
                $overdueGraceDays = max(0, (int) ($decoded['overdueGraceDays'] ?? 0));
                $resellerOnlyTempo = (bool) ($decoded['resellerOnlyTempo'] ?? false);
            }
        }

        if ($resellerOnlyTempo && $customer->customer_type !== 'business') {
            return [
                'allowed' => false,
                'credit_limit' => $creditLimit,
                'current_receivable' => 0.0,
                'available_credit' => 0.0,
                'overdue_count' => 0,
                'requires_supervisor_approval' => true,
                'reason' => 'Pembayaran Tempo hanya diizinkan untuk pelanggan Reseller.',
            ];
        }

        if ($minTempoTransaction > 0 && $transactionAmount < $minTempoTransaction) {
            return [
                'allowed' => false,
                'credit_limit' => $creditLimit,
                'current_receivable' => 0.0,
                'available_credit' => $creditLimit,
                'overdue_count' => 0,
                'requires_supervisor_approval' => false,
                'reason' => 'Minimal transaksi Tempo adalah Rp ' . number_format($minTempoTransaction, 0, ',', '.') . '.',
            ];
        }

        if ($profileStatus === 'revoked' || $profileStatus === 'suspended') {
            return [
                'allowed' => false,
                'credit_limit' => $creditLimit,
                'current_receivable' => 0.0,
                'available_credit' => 0.0,
                'overdue_count' => 0,
                'requires_supervisor_approval' => true,
                'reason' => "Fasilitas kredit pelanggan sedang di-{$profileStatus}.",
            ];
        }

        // 3. Hitung total piutang berjalan di Modul 6 (receivables)
        $currentReceivables = (float) DB::table('receivables')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('status', ['unpaid', 'partially_paid'])
            ->sum('remaining_amount');

        // Cek apakah ada faktur lewat jatuh tempo (overdue + grace period)
        $overdueCutoff = now()->subDays($overdueGraceDays)->toDateString();
        $overdueCount = DB::table('receivables')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('status', ['unpaid', 'partially_paid'])
            ->where('due_date', '<', $overdueCutoff)
            ->count();

        $unpaidInvoiceCount = DB::table('receivables')
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->whereIn('status', ['unpaid', 'partially_paid'])
            ->count();

        $newTotal = $currentReceivables + $transactionAmount;
        $availableCredit = max(0.0, $creditLimit - $currentReceivables);

        // Jika ada faktur overdue dan allow_overdue = false
        if ($overdueCount > 0 && !$allowOverdue) {
            return [
                'allowed' => false,
                'credit_limit' => $creditLimit,
                'current_receivable' => $currentReceivables,
                'available_credit' => $availableCredit,
                'overdue_count' => $overdueCount,
                'requires_supervisor_approval' => true,
                'reason' => "Terdapat {$overdueCount} faktur piutang pelanggan yang telah melewati tanggal jatuh tempo.",
            ];
        }

        if ($maxUnpaidInvoices > 0 && $unpaidInvoiceCount >= $maxUnpaidInvoices) {
            return [
                'allowed' => false,
                'credit_limit' => $creditLimit,
                'current_receivable' => $currentReceivables,
                'available_credit' => $availableCredit,
                'overdue_count' => $overdueCount,
                'requires_supervisor_approval' => true,
                'reason' => "Jumlah nota piutang belum lunas ({$unpaidInvoiceCount}) telah mencapai batas maksimal ({$maxUnpaidInvoices} nota).",
            ];
        }

        // Jika transaksi melebihi batas plafon
        if ($creditLimit > 0 && $newTotal > $creditLimit) {
            return [
                'allowed' => false,
                'credit_limit' => $creditLimit,
                'current_receivable' => $currentReceivables,
                'available_credit' => $availableCredit,
                'overdue_count' => $overdueCount,
                'requires_supervisor_approval' => true,
                'reason' => "Total piutang (Rp " . number_format($newTotal, 0, ',', '.') . ") melebihi batas plafon kredit (Rp " . number_format($creditLimit, 0, ',', '.') . ").",
            ];
        }

        // Jika belum memiliki plafon kredit yang disetujui (creditLimit = 0)
        if ($creditLimit <= 0) {
            return [
                'allowed' => false,
                'credit_limit' => 0.0,
                'current_receivable' => $currentReceivables,
                'available_credit' => 0.0,
                'overdue_count' => $overdueCount,
                'requires_supervisor_approval' => true,
                'reason' => "Pelanggan belum memiliki alokasi batas plafon kredit yang disetujui.",
            ];
        }

        return [
            'allowed' => true,
            'credit_limit' => $creditLimit,
            'current_receivable' => $currentReceivables,
            'available_credit' => $availableCredit,
            'overdue_count' => 0,
            'requires_supervisor_approval' => false,
            'reason' => null,
        ];
    }
}
