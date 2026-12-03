<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class PlatformFinanceController extends Controller
{
    public const INCOME_CATEGORIES = [
        'Langganan Paket & Add-On',
        'Jasa Setup & Implementasi',
        'Migrasi Data & Kustomisasi',
        'Pelatihan & Konsultasi',
        'Pendapatan Lain-lain',
    ];

    public const EXPENSE_CATEGORIES = [
        'Infrastruktur Cloud & Server',
        'Domain, SSL & Lisensi Software',
        'Gaji, Tunjangan & Komisi Tim',
        'Biaya Payment Gateway & MDR QRIS',
        'Marketing, Iklan & Promosi',
        'Pajak Perusahaan & Administrasi Bank',
        'Operasional Kantor & Lain-lain',
    ];

    private function ensureFinanceAccess(Request $request): ?JsonResponse
    {
        $user = $request->user();
        $role = strtolower((string) ($user?->role ?? ''));
        if (!$user || !in_array($role, ['super_admin', 'platform_finance'], true)) {
            return ApiResponse::error(
                title: 'Akses Keuangan Platform Ditolak',
                message: 'Hanya Super Admin atau Tim Finance Platform yang berhak mengakses Keuangan Platform.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_PLATFORM_FINANCE_ONLY'
            );
        }

        return null;
    }

    public static function ensureDefaultAccounts(): void
    {
        if (!Schema::hasTable('platform_finance_accounts')) {
            return;
        }
        if (DB::table('platform_finance_accounts')->count() > 0) {
            return;
        }

        $now = now();
        $defaults = [
            [
                'code' => 'BANK-BCA',
                'name' => 'Bank BCA Operasional',
                'account_type' => 'bank',
                'bank_name' => 'BCA',
                'account_number' => '1234567890',
                'account_holder' => 'PT SalamPOS Teknologi Indonesia',
                'opening_balance' => 0,
                'is_active' => true,
                'is_billing_channel' => true,
                'notes' => 'Rekening utama penerimaan transfer manual & operasional',
            ],
            [
                'code' => 'BANK-MANDIRI',
                'name' => 'Bank Mandiri Perusahaan',
                'account_type' => 'bank',
                'bank_name' => 'Mandiri',
                'account_number' => '1400098765432',
                'account_holder' => 'PT SalamPOS Teknologi Indonesia',
                'opening_balance' => 0,
                'is_active' => true,
                'is_billing_channel' => true,
                'notes' => 'Rekening cadangan & pembayaran vendor/cloud',
            ],
            [
                'code' => 'QRIS-GW',
                'name' => 'Dompet Settlement QRIS & Gateway',
                'account_type' => 'gateway',
                'bank_name' => null,
                'account_number' => 'QRIS-MIDTRANS',
                'account_holder' => 'PT SalamPOS Teknologi Indonesia',
                'opening_balance' => 0,
                'is_active' => true,
                'is_billing_channel' => false,
                'notes' => 'Penampungan sementara pembayaran QRIS & Payment Gateway sebelum cair ke bank',
            ],
            [
                'code' => 'KAS-KANTOR',
                'name' => 'Kas Kecil Operasional Kantor',
                'account_type' => 'cash',
                'bank_name' => null,
                'account_number' => '-',
                'account_holder' => 'Finance SalamPOS',
                'opening_balance' => 0,
                'is_active' => true,
                'is_billing_channel' => false,
                'notes' => 'Kas tunai operasional harian kantor',
            ],
        ];

        foreach ($defaults as $acc) {
            DB::table('platform_finance_accounts')->insert(array_merge($acc, [
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }
    }

    public static function recordInvoiceIncome(object $invoice, ?int $actorUserId = null): void
    {
        try {
            if (!Schema::hasTable('platform_finance_accounts') || !Schema::hasTable('platform_finance_transactions')) {
                return;
            }
            if ((float) ($invoice->total_payable ?? 0) <= 0) {
                return;
            }
            if (DB::table('platform_finance_transactions')->where('saas_invoice_id', $invoice->id)->exists()) {
                return;
            }

            self::ensureDefaultAccounts();

            $mode = strtolower((string) ($invoice->payment_mode ?? 'manual_transfer'));
            $account = null;

            if (in_array($mode, ['qris', 'payment_gateway'], true)) {
                $account = DB::table('platform_finance_accounts')->where('code', 'QRIS-GW')->first();
            } else {
                $channelText = strtolower((string) ($invoice->payment_channel ?? '') . ' ' . (string) ($invoice->notes ?? ''));
                $bankAccounts = DB::table('platform_finance_accounts')
                    ->where('account_type', 'bank')
                    ->where('is_active', true)
                    ->orderBy('id')
                    ->get();

                foreach ($bankAccounts as $cand) {
                    $accNum = strtolower(trim((string) ($cand->account_number ?? '')));
                    $bName = strtolower(trim((string) ($cand->bank_name ?? '')));
                    if (($accNum !== '' && $accNum !== '-' && str_contains($channelText, $accNum))
                        || ($bName !== '' && str_contains($channelText, $bName))) {
                        $account = $cand;
                        break;
                    }
                }

                if (!$account) {
                    $account = DB::table('platform_finance_accounts')
                        ->where('account_type', 'bank')
                        ->where('is_active', true)
                        ->where('is_billing_channel', true)
                        ->orderBy('id')
                        ->first()
                        ?? DB::table('platform_finance_accounts')->where('code', 'BANK-BCA')->first();
                }
            }

            $account = $account
                ?? DB::table('platform_finance_accounts')->where('is_active', true)->orderBy('id')->first();

            if (!$account) {
                return;
            }

            $tenantName = DB::table('tenants')->where('id', $invoice->tenant_id)->value('name') ?: "Tenant #{$invoice->tenant_id}";
            $planName = DB::table('subscription_plans')->where('id', $invoice->subscription_plan_id)->value('name') ?: 'Langganan';
            $txDate = !empty($invoice->paid_at) ? Carbon::parse($invoice->paid_at)->toDateString() : now()->toDateString();

            DB::table('platform_finance_transactions')->insert([
                'tx_number' => 'PFIN-' . now()->format('Ym') . '-' . str_pad((string) $invoice->id, 5, '0', STR_PAD_LEFT),
                'account_id' => $account->id,
                'to_account_id' => null,
                'tx_type' => 'income',
                'category' => 'Langganan Paket & Add-On',
                'amount' => (float) $invoice->total_payable,
                'tx_date' => $txDate,
                'description' => "Pelunasan {$invoice->invoice_number} — {$tenantName} ({$planName} {$invoice->duration_months} bln, via " . ($invoice->payment_channel ?: $mode) . ')',
                'reference_number' => $invoice->gateway_reference ?: $invoice->invoice_number,
                'saas_invoice_id' => $invoice->id,
                'proof_path' => $invoice->proof_path ?? null,
                'created_by_user_id' => $actorUserId ?? ($invoice->verified_by_user_id ?? null),
                'created_at' => $invoice->paid_at ?? now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable) {
            // Jangan gagalkan pelunasan invoice bila sinkronisasi kas bermasalah
        }
    }

    private function syncUnrecordedPaidInvoices(): void
    {
        self::ensureDefaultAccounts();
        $paidInvoices = DB::table('saas_invoices')
            ->where('status', 'paid')
            ->where('total_payable', '>', 0)
            ->whereNotIn('id', function ($q) {
                $q->select('saas_invoice_id')
                    ->from('platform_finance_transactions')
                    ->whereNotNull('saas_invoice_id');
            })
            ->orderBy('id')
            ->limit(100)
            ->get();

        foreach ($paidInvoices as $inv) {
            self::recordInvoiceIncome($inv, $inv->verified_by_user_id ?? null);
        }
    }

    public function overview(Request $request): JsonResponse
    {
        if ($err = $this->ensureFinanceAccess($request)) {
            return $err;
        }

        $this->syncUnrecordedPaidInvoices();

        $period = trim((string) $request->query('period', now()->format('Y-m')));
        $accountFilter = $request->query('account_id') ? (int) $request->query('account_id') : null;
        $txTypeFilter = trim((string) $request->query('tx_type', 'all'));
        $search = strtolower(trim((string) $request->query('search', '')));

        // 1. Accounts & Live Computed Balances
        $rawAccounts = DB::table('platform_finance_accounts')->orderBy('id')->get();
        $incomeByAcc = DB::table('platform_finance_transactions')
            ->where('tx_type', 'income')
            ->groupBy('account_id')
            ->selectRaw('account_id, SUM(amount) as total')
            ->pluck('total', 'account_id');
        $expenseByAcc = DB::table('platform_finance_transactions')
            ->where('tx_type', 'expense')
            ->groupBy('account_id')
            ->selectRaw('account_id, SUM(amount) as total')
            ->pluck('total', 'account_id');
        $transferOutByAcc = DB::table('platform_finance_transactions')
            ->where('tx_type', 'transfer')
            ->groupBy('account_id')
            ->selectRaw('account_id, SUM(amount) as total')
            ->pluck('total', 'account_id');
        $transferInByAcc = DB::table('platform_finance_transactions')
            ->where('tx_type', 'transfer')
            ->whereNotNull('to_account_id')
            ->groupBy('to_account_id')
            ->selectRaw('to_account_id, SUM(amount) as total')
            ->pluck('total', 'to_account_id');

        $totalBalance = 0.0;
        $accounts = $rawAccounts->map(function ($acc) use ($incomeByAcc, $expenseByAcc, $transferOutByAcc, $transferInByAcc, &$totalBalance) {
            $opening = (float) $acc->opening_balance;
            $in = (float) ($incomeByAcc[$acc->id] ?? 0) + (float) ($transferInByAcc[$acc->id] ?? 0);
            $out = (float) ($expenseByAcc[$acc->id] ?? 0) + (float) ($transferOutByAcc[$acc->id] ?? 0);
            $balance = $opening + $in - $out;
            if ($acc->is_active) {
                $totalBalance += $balance;
            }
            return [
                'id' => (int) $acc->id,
                'code' => $acc->code,
                'name' => $acc->name,
                'account_type' => $acc->account_type,
                'bank_name' => $acc->bank_name ?? null,
                'account_number' => $acc->account_number,
                'account_holder' => $acc->account_holder,
                'opening_balance' => $opening,
                'current_balance' => $balance,
                'total_in' => $in,
                'total_out' => $out,
                'is_active' => (bool) $acc->is_active,
                'is_billing_channel' => (bool) ($acc->is_billing_channel ?? false),
                'notes' => $acc->notes,
            ];
        })->values();

        // 2. Current Month Summary KPIs
        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();
        $incomeThisMonth = (float) DB::table('platform_finance_transactions')
            ->where('tx_type', 'income')
            ->whereBetween('tx_date', [$monthStart, $monthEnd])
            ->sum('amount');
        $expenseThisMonth = (float) DB::table('platform_finance_transactions')
            ->where('tx_type', 'expense')
            ->whereBetween('tx_date', [$monthStart, $monthEnd])
            ->sum('amount');
        $netThisMonth = $incomeThisMonth - $expenseThisMonth;
        $marginPct = $incomeThisMonth > 0 ? round(($netThisMonth / $incomeThisMonth) * 100, 1) : 0;

        // 3. 6-Month Cashflow Trend
        $monthlyTrend = [];
        for ($i = 5; $i >= 0; $i--) {
            $dt = now()->subMonths($i);
            $mStart = $dt->copy()->startOfMonth()->toDateString();
            $mEnd = $dt->copy()->endOfMonth()->toDateString();
            $inc = (float) DB::table('platform_finance_transactions')
                ->where('tx_type', 'income')
                ->whereBetween('tx_date', [$mStart, $mEnd])
                ->sum('amount');
            $exp = (float) DB::table('platform_finance_transactions')
                ->where('tx_type', 'expense')
                ->whereBetween('tx_date', [$mStart, $mEnd])
                ->sum('amount');
            $monthlyTrend[] = [
                'month' => $dt->format('Y-m'),
                'label' => $dt->translatedFormat('M Y'),
                'income' => $inc,
                'expense' => $exp,
                'net' => $inc - $exp,
            ];
        }

        // 4. Ledger Transactions (Filtered)
        $txQuery = DB::table('platform_finance_transactions as tx')
            ->leftJoin('platform_finance_accounts as a1', 'a1.id', '=', 'tx.account_id')
            ->leftJoin('platform_finance_accounts as a2', 'a2.id', '=', 'tx.to_account_id')
            ->leftJoin('users as u', 'u.id', '=', 'tx.created_by_user_id')
            ->leftJoin('saas_invoices as inv', 'inv.id', '=', 'tx.saas_invoice_id')
            ->select(
                'tx.*',
                'a1.name as account_name',
                'a2.name as to_account_name',
                'u.name as creator_name',
                'inv.invoice_number as linked_invoice_number'
            )
            ->orderByDesc('tx.tx_date')
            ->orderByDesc('tx.id');

        if ($accountFilter) {
            $txQuery->where(function ($q) use ($accountFilter) {
                $q->where('tx.account_id', $accountFilter)
                    ->orWhere('tx.to_account_id', $accountFilter);
            });
        }
        if ($txTypeFilter !== '' && $txTypeFilter !== 'all') {
            $txQuery->where('tx.tx_type', $txTypeFilter);
        }
        if ($search !== '') {
            $txQuery->where(function ($q) use ($search) {
                $q->where('tx.tx_number', 'like', "%{$search}%")
                    ->orWhere('tx.description', 'like', "%{$search}%")
                    ->orWhere('tx.category', 'like', "%{$search}%")
                    ->orWhere('tx.reference_number', 'like', "%{$search}%");
            });
        }

        $transactions = $txQuery->limit(150)->get()->map(fn ($r) => [
            'id' => (int) $r->id,
            'tx_number' => $r->tx_number,
            'account_id' => (int) $r->account_id,
            'account_name' => $r->account_name ?: '-',
            'to_account_id' => $r->to_account_id ? (int) $r->to_account_id : null,
            'to_account_name' => $r->to_account_name,
            'tx_type' => $r->tx_type,
            'category' => $r->category,
            'amount' => (float) $r->amount,
            'tx_date' => $r->tx_date,
            'description' => $r->description,
            'reference_number' => $r->reference_number,
            'saas_invoice_id' => $r->saas_invoice_id ? (int) $r->saas_invoice_id : null,
            'linked_invoice_number' => $r->linked_invoice_number,
            'has_proof' => !empty($r->proof_path),
            'creator_name' => $r->creator_name ?: 'Otomatis Sistem',
            'created_at' => $r->created_at,
        ]);

        // 5. P&L Report for Selected Period (YYYY-MM or 'all')
        $pnlBase = DB::table('platform_finance_transactions')
            ->whereIn('tx_type', ['income', 'expense']);
        if ($period !== '' && $period !== 'all' && preg_match('/^\d{4}-\d{2}$/', $period)) {
            $pStart = Carbon::createFromFormat('Y-m', $period)->startOfMonth()->toDateString();
            $pEnd = Carbon::createFromFormat('Y-m', $period)->endOfMonth()->toDateString();
            $pnlBase->whereBetween('tx_date', [$pStart, $pEnd]);
        }

        $pnlRows = $pnlBase
            ->groupBy('tx_type', 'category')
            ->selectRaw('tx_type, category, SUM(amount) as total, COUNT(*) as tx_count')
            ->get();

        $incomeByCategory = $pnlRows->where('tx_type', 'income')->values()->map(fn ($r) => [
            'category' => $r->category,
            'total' => (float) $r->total,
            'tx_count' => (int) $r->tx_count,
        ]);
        $expenseByCategory = $pnlRows->where('tx_type', 'expense')->values()->map(fn ($r) => [
            'category' => $r->category,
            'total' => (float) $r->total,
            'tx_count' => (int) $r->tx_count,
        ]);
        $pnlTotalIncome = (float) $incomeByCategory->sum('total');
        $pnlTotalExpense = (float) $expenseByCategory->sum('total');

        return ApiResponse::success([
            'summary' => [
                'total_balance' => $totalBalance,
                'income_this_month' => $incomeThisMonth,
                'expense_this_month' => $expenseThisMonth,
                'net_profit_this_month' => $netThisMonth,
                'profit_margin_pct' => $marginPct,
            ],
            'monthly_trend' => $monthlyTrend,
            'accounts' => $accounts,
            'transactions' => $transactions,
            'pnl' => [
                'period' => $period ?: 'all',
                'income_by_category' => $incomeByCategory,
                'expense_by_category' => $expenseByCategory,
                'total_income' => $pnlTotalIncome,
                'total_expense' => $pnlTotalExpense,
                'net_profit' => $pnlTotalIncome - $pnlTotalExpense,
            ],
            'categories' => [
                'income' => self::INCOME_CATEGORIES,
                'expense' => self::EXPENSE_CATEGORIES,
            ],
        ], 'Ringkasan keuangan & arus kas Platform SalamPOS.');
    }

    public function storeTransaction(Request $request): JsonResponse
    {
        if ($err = $this->ensureFinanceAccess($request)) {
            return $err;
        }

        self::ensureDefaultAccounts();

        $validated = $request->validate([
            'tx_type' => ['required', 'in:income,expense,transfer'],
            'account_id' => ['required', 'integer', 'exists:platform_finance_accounts,id'],
            'to_account_id' => ['nullable', 'integer', 'exists:platform_finance_accounts,id'],
            'category' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'tx_date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:500'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:4096'],
        ]);

        if ($validated['tx_type'] === 'transfer') {
            if (empty($validated['to_account_id']) || (int) $validated['to_account_id'] === (int) $validated['account_id']) {
                return ApiResponse::error(
                    title: 'Rekening Tujuan Tidak Valid',
                    message: 'Untuk transfer antar rekening, pilih rekening tujuan yang berbeda dari rekening asal.',
                    statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                    errorCode: 'ERR_INVALID_TRANSFER_ACCOUNT'
                );
            }
        }

        $proofPath = null;
        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store('platform_finance_proofs', 'local');
        }

        $prefix = match ($validated['tx_type']) {
            'income' => 'PFIN-IN',
            'expense' => 'PFIN-OUT',
            default => 'PFIN-TRF',
        };
        $txNumber = $prefix . '-' . now()->format('Ym') . '-' . strtoupper(substr(uniqid('', true), -5));

        $id = DB::table('platform_finance_transactions')->insertGetId([
            'tx_number' => $txNumber,
            'account_id' => (int) $validated['account_id'],
            'to_account_id' => $validated['tx_type'] === 'transfer' ? (int) $validated['to_account_id'] : null,
            'tx_type' => $validated['tx_type'],
            'category' => trim($validated['category']),
            'amount' => (float) $validated['amount'],
            'tx_date' => $validated['tx_date'],
            'description' => trim($validated['description']),
            'reference_number' => !empty($validated['reference_number']) ? trim($validated['reference_number']) : null,
            'saas_invoice_id' => null,
            'proof_path' => $proofPath,
            'created_by_user_id' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            DB::table('activity_logs')->insert([
                'tenant_id' => 1,
                'branch_id' => null,
                'user_id' => $request->user()->id,
                'module' => 'platform',
                'action' => 'PLATFORM_FINANCE_' . strtoupper($validated['tx_type']),
                'description' => "Mencatat transaksi {$txNumber} ({$validated['category']}) sebesar Rp " . number_format((float) $validated['amount'], 0, ',', '.') . " — {$validated['description']}",
                'subject_type' => 'PlatformFinanceTransaction',
                'subject_id' => $id,
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // ignore
        }

        return ApiResponse::success(['id' => $id, 'tx_number' => $txNumber], 'Transaksi keuangan platform berhasil dicatat.', Response::HTTP_CREATED);
    }

    public function showProof(Request $request, int $id)
    {
        if ($err = $this->ensureFinanceAccess($request)) {
            return $err;
        }

        $tx = DB::table('platform_finance_transactions')->where('id', $id)->first();
        if (!$tx || !$tx->proof_path || !Storage::disk('local')->exists($tx->proof_path)) {
            abort(404, 'Bukti transaksi tidak ditemukan.');
        }

        return Storage::disk('local')->response($tx->proof_path);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        if ($err = $this->ensureFinanceAccess($request)) {
            return $err;
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:120'],
            'account_type' => ['required', 'in:bank,ewallet,gateway,cash'],
            'bank_name' => ['nullable', 'string', 'max:60'],
            'account_number' => ['nullable', 'string', 'max:60'],
            'account_holder' => ['nullable', 'string', 'max:120'],
            'opening_balance' => ['required', 'numeric', 'min:0'],
            'is_billing_channel' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $code = strtoupper(trim($validated['code']));
        if (DB::table('platform_finance_accounts')->where('code', $code)->exists()) {
            return ApiResponse::error(
                title: 'Kode Rekening Sudah Ada',
                message: "Kode rekening {$code} sudah terdaftar.",
                statusCode: Response::HTTP_UNPROCESSABLE_ENTITY,
                errorCode: 'ERR_DUPLICATE_ACCOUNT_CODE'
            );
        }

        $isBank = $validated['account_type'] === 'bank';
        $id = DB::table('platform_finance_accounts')->insertGetId([
            'code' => $code,
            'name' => trim($validated['name']),
            'account_type' => $validated['account_type'],
            'bank_name' => $isBank ? (trim((string) ($validated['bank_name'] ?? '')) ?: null) : null,
            'account_number' => $validated['account_number'] ?? null,
            'account_holder' => $validated['account_holder'] ?? null,
            'opening_balance' => (float) $validated['opening_balance'],
            'is_active' => true,
            'is_billing_channel' => $isBank && (bool) ($validated['is_billing_channel'] ?? false),
            'notes' => $validated['notes'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        PlatformBillingController::syncPaymentConfigBanksSnapshot();

        return ApiResponse::success(['id' => $id], 'Rekening kas/bank platform berhasil ditambahkan.', Response::HTTP_CREATED);
    }

    public function updateAccount(Request $request, int $id): JsonResponse
    {
        if ($err = $this->ensureFinanceAccess($request)) {
            return $err;
        }

        $acc = DB::table('platform_finance_accounts')->where('id', $id)->first();
        if (!$acc) {
            return ApiResponse::error(
                title: 'Rekening Tidak Ditemukan',
                message: "Rekening ID {$id} tidak ditemukan.",
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_ACCOUNT_NOT_FOUND'
            );
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'account_type' => ['required', 'in:bank,ewallet,gateway,cash'],
            'bank_name' => ['nullable', 'string', 'max:60'],
            'account_number' => ['nullable', 'string', 'max:60'],
            'account_holder' => ['nullable', 'string', 'max:120'],
            'opening_balance' => ['required', 'numeric', 'min:0'],
            'is_active' => ['required', 'boolean'],
            'is_billing_channel' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $isBank = $validated['account_type'] === 'bank';
        $isActive = (bool) $validated['is_active'];
        $isBilling = $isBank && $isActive && array_key_exists('is_billing_channel', $validated)
            ? (bool) $validated['is_billing_channel']
            : ($isBank && $isActive ? (bool) ($acc->is_billing_channel ?? false) : false);

        DB::table('platform_finance_accounts')->where('id', $id)->update([
            'name' => trim($validated['name']),
            'account_type' => $validated['account_type'],
            'bank_name' => $isBank ? (trim((string) ($validated['bank_name'] ?? '')) ?: ($acc->bank_name ?? null)) : null,
            'account_number' => $validated['account_number'] ?? null,
            'account_holder' => $validated['account_holder'] ?? null,
            'opening_balance' => (float) $validated['opening_balance'],
            'is_active' => $isActive,
            'is_billing_channel' => $isBilling,
            'notes' => $validated['notes'] ?? null,
            'updated_at' => now(),
        ]);

        PlatformBillingController::syncPaymentConfigBanksSnapshot();

        return ApiResponse::success(['id' => $id], 'Rekening kas/bank platform berhasil diperbarui.');
    }
}
