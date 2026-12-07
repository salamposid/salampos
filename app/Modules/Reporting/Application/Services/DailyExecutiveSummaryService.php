<?php

namespace App\Modules\Reporting\Application\Services;

use App\Core\Events\EventEnvelope;
use App\Core\Outbox\OutboxService;
use App\Models\User;
use App\Modules\Reporting\Domain\Models\ReportCategory;
use App\Modules\Reporting\Domain\Models\ReportDefinition;
use App\Modules\Reporting\Domain\Models\ReportSchedule;
use App\Modules\Reporting\Domain\Models\ReportSubscription;
use App\Modules\Sales\Domain\Models\CashierShift;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DailyExecutiveSummaryService
{
    public function __construct(
        protected AnalyticsAggregationService $analyticsService,
        protected OutboxService $outboxService
    ) {}

    /**
     * Susun Data & Teks Ringkasan Eksekutif Harian (WhatsApp & Email)
     */
    public function generateSummary(int $tenantId, ?string $targetDate = null, ?int $branchId = null): array
    {
        $date = $targetDate ? Carbon::parse($targetDate)->toDateString() : Carbon::today()->toDateString();
        $dateFormatted = Carbon::parse($date)->locale('id')->isoFormat('dddd, D MMMM Y');

        // 0. Validasi cabang: hanya cabang milik tenant ini yang boleh menjadi filter
        $branchName = 'Semua Cabang';
        if ($branchId) {
            $branch = DB::table('branches')
                ->where('tenant_id', $tenantId)
                ->where('id', $branchId)
                ->first();

            if ($branch) {
                $branchName = $branch->name;
                $branchId = (int) $branch->id;
            } else {
                $branchId = null;
            }
        }

        // 1. Dapatkan agregasi analitik penjualan (period='custom' agar targetDate historis akurat — BF-RPT-003)
        $dashboard = $this->analyticsService->getExecutiveDashboard($tenantId, $branchId, $date, 'custom');

        // 2. Info Tenant & Cabang
        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        $tenantName = $tenant ? $tenant->name : 'SalamPOS Store';
        $ownerPhone = $tenant?->phone ?? '';
        $ownerEmail = $tenant?->email ?? '';

        // 3. Rekap Shift & Kas Laci Hari Ini
        $shiftsQuery = CashierShift::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereDate('opened_at', $date);

        if ($branchId) {
            $shiftsQuery->where('branch_id', $branchId);
        }

        $shifts = $shiftsQuery->get();
        $totalClosingCash = (float) $shifts->sum('actual_cash');
        $totalCashDifference = (float) $shifts->sum('cash_difference');
        $shiftCount = $shifts->count();

        $cashStatusText = 'Tidak ada selisih kas (Klop)';
        if ($totalCashDifference > 0) {
            $cashStatusText = 'Lebih Kas: +Rp ' . number_format($totalCashDifference, 0, ',', '.');
        } elseif ($totalCashDifference < 0) {
            $cashStatusText = 'Kurang Kas: -Rp ' . number_format(abs($totalCashDifference), 0, ',', '.');
        }

        $kpis = $dashboard['kpis'];
        $netSalesFormatted = 'Rp ' . number_format($kpis['net_sales'], 0, ',', '.');
        $grossProfitFormatted = 'Rp ' . number_format($kpis['gross_profit'], 0, ',', '.');
        $aovFormatted = 'Rp ' . number_format($kpis['average_order_value'], 0, ',', '.');
        $cashFormatted = 'Rp ' . number_format($totalClosingCash, 0, ',', '.');

        // 4. Susun Format Pesan WhatsApp
        $waLines = [];
        $waLines[] = "📊 *SALAMPOS 2.0 — REKAP EKSEKUTIF HARIAN*";
        $waLines[] = "🏢 *Usaha:* {$tenantName}";
        $waLines[] = "📍 *Cabang:* {$branchName}";
        $waLines[] = "📅 *Tanggal:* {$dateFormatted}";
        $waLines[] = "";
        $waLines[] = "💵 *PENJUALAN & OMZET:*";
        $waLines[] = "• Omzet Bersih: *{$netSalesFormatted}* ({$kpis['total_orders']} Transaksi)";
        $waLines[] = "• Laba Kotor: *{$grossProfitFormatted}* (Margin {$kpis['margin_percent']}%)";
        $waLines[] = "• Rata-rata Keranjang (AOV): {$aovFormatted}";
        $waLines[] = "";
        $waLines[] = "💼 *KAS & OPERASIONAL KASIR:*";
        $waLines[] = "• Total Kas Fisik Laci: {$cashFormatted} ({$shiftCount} Sesi Shift)";
        $waLines[] = "• Status Rekonsiliasi: *{$cashStatusText}*";

        if (!empty($dashboard['top_products'])) {
            $waLines[] = "";
            $waLines[] = "🏆 *PRODUK TERLARIS HARI INI:*";
            foreach (array_slice($dashboard['top_products'], 0, 3) as $idx => $prod) {
                $num = $idx + 1;
                $pNet = 'Rp ' . number_format($prod['net_sales'], 0, ',', '.');
                $waLines[] = "{$num}. {$prod['product_name']} ({$prod['quantity_sold']} terjual - {$pNet})";
            }
        }

        if (!empty($dashboard['low_stock_alerts'])) {
            $waLines[] = "";
            $waLines[] = "⚠️ *PERINGATAN STOK KRITIS:*";
            $waLines[] = "• " . count($dashboard['low_stock_alerts']) . " produk berada di bawah batas minimum reorder!";
        }

        $waLines[] = "";
        $waLines[] = "📌 *UTANG & PIUTANG BERJALAN:*";
        $waLines[] = "• Piutang Pelanggan: Rp " . number_format($dashboard['finance_summary']['unpaid_receivables'], 0, ',', '.');
        $waLines[] = "• Utang Pemasok: Rp " . number_format($dashboard['finance_summary']['unpaid_payables'], 0, ',', '.');
        $waLines[] = "";
        $waLines[] = "Laporan lengkap & analitik dapat diakses di Dashboard SalamPOS.";

        $whatsappText = implode("\n", $waLines);

        return [
            'tenant_id' => $tenantId,
            'tenant_name' => $tenantName,
            'owner_phone' => $ownerPhone,
            'owner_email' => $ownerEmail,
            'branch_id' => $branchId,
            'branch_name' => $branchName,
            'date' => $date,
            'date_formatted' => $dateFormatted,
            'kpis' => $kpis,
            'cash_summary' => [
                'total_closing_cash' => $totalClosingCash,
                'total_cash_difference' => $totalCashDifference,
                'shift_count' => $shiftCount,
                'status_text' => $cashStatusText,
            ],
            'top_products' => $dashboard['top_products'],
            'low_stock_alerts' => $dashboard['low_stock_alerts'],
            'finance_summary' => $dashboard['finance_summary'],
            'whatsapp_message' => $whatsappText,
            'email_subject' => "Rekap Harian {$tenantName} ({$dateFormatted}): Omzet {$netSalesFormatted}",
        ];
    }

    /**
     * Kirimkan Ringkasan Eksekutif ke WhatsApp / Email (Manual Trigger atau Cron Scheduler)
     */
    public function dispatchSummary(
        int $tenantId,
        ?string $targetDate = null,
        ?int $branchId = null,
        string $channel = 'all', // all, whatsapp, email
        ?string $customTarget = null,
        ?int $userId = null
    ): array {
        $summary = $this->generateSummary($tenantId, $targetDate, $branchId);
        $date = $summary['date'];

        $dispatched = [
            'whatsapp' => [],
            'email' => [],
        ];

        // Dapatkan penerima: hanya anggota aktif tenant ini (owner diutamakan)
        $targetUser = null;
        if ($userId) {
            $targetUser = User::withoutGlobalScopes()
                ->whereIn('id', $this->tenantMemberIds($tenantId))
                ->find($userId);
        }
        if (!$targetUser) {
            $targetUser = $this->resolveTenantOwner($tenantId);
        }
        if (!$targetUser) {
            return [
                'status' => 'failed',
                'message' => 'Ringkasan tidak dapat dikirim: tenant ini belum memiliki anggota aktif sebagai penerima.',
                'date' => $date,
                'summary' => $summary,
                'dispatched' => $dispatched,
            ];
        }
        $targetUserId = $targetUser->id;

        // 1. Pengiriman Kanal WhatsApp
        if (in_array($channel, ['all', 'whatsapp'], true)) {
            $waTarget = $customTarget ?? $summary['owner_phone'];
            if (!$waTarget) {
                $waTarget = $targetUser->phone ?? '';
            }

            // Simpan ke system_notifications (Kanal WhatsApp)
            $notifId = DB::table('system_notifications')->insertGetId([
                'tenant_id' => $tenantId,
                'user_id' => $targetUserId,
                'template_id' => null,
                'title' => "Rekap Harian SalamPOS ({$summary['date_formatted']})",
                'body' => $summary['whatsapp_message'],
                'category' => 'sales',
                'channel' => 'whatsapp',
                'action_url' => '/dashboard',
                'source_type' => 'daily_executive_summary',
                'source_id' => null,
                'is_read' => false,
                'delivery_status' => 'sent',
                'sent_at' => now(),
                'external_message_id' => 'WA-SUMM-' . date('Ymd') . '-' . rand(1000, 9999),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Rekam Event ke Transactional Outbox
            $envelope = EventEnvelope::create(
                eventType: 'reporting.daily_summary.whatsapp_dispatched',
                aggregateType: 'DailySummary',
                aggregateId: $notifId,
                tenantId: $tenantId,
                branchId: $branchId,
                data: [
                    'recipient' => $waTarget,
                    'date' => $date,
                    'net_sales' => $summary['kpis']['net_sales'],
                    'total_orders' => $summary['kpis']['total_orders'],
                    'dispatched_at' => now()->toIso8601String(),
                ]
            );
            $this->outboxService->record($envelope);

            $dispatched['whatsapp'][] = [
                'recipient' => $waTarget,
                'notification_id' => $notifId,
                'status' => 'sent',
            ];
        }

        // 2. Pengiriman Kanal Email
        if (in_array($channel, ['all', 'email'], true)) {
            $emailTarget = $customTarget && filter_var($customTarget, FILTER_VALIDATE_EMAIL)
                ? $customTarget
                : ($summary['owner_email'] ?: ($targetUser->email ?? ''));

            // Simpan ke system_notifications (Kanal Email)
            $notifId = DB::table('system_notifications')->insertGetId([
                'tenant_id' => $tenantId,
                'user_id' => $targetUserId,
                'template_id' => null,
                'title' => $summary['email_subject'],
                'body' => $summary['whatsapp_message'],
                'category' => 'sales',
                'channel' => 'email',
                'action_url' => '/dashboard',
                'source_type' => 'daily_executive_summary',
                'source_id' => null,
                'is_read' => false,
                'delivery_status' => 'sent',
                'sent_at' => now(),
                'external_message_id' => 'EML-SUMM-' . date('Ymd') . '-' . rand(1000, 9999),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Rekam Event ke Transactional Outbox
            $envelope = EventEnvelope::create(
                eventType: 'reporting.daily_summary.email_dispatched',
                aggregateType: 'DailySummary',
                aggregateId: $notifId,
                tenantId: $tenantId,
                branchId: $branchId,
                data: [
                    'recipient' => $emailTarget,
                    'subject' => $summary['email_subject'],
                    'date' => $date,
                    'dispatched_at' => now()->toIso8601String(),
                ]
            );
            $this->outboxService->record($envelope);

            $dispatched['email'][] = [
                'recipient' => $emailTarget,
                'notification_id' => $notifId,
                'status' => 'sent',
            ];
        }

        return [
            'status' => 'success',
            'message' => "Ringkasan eksekutif harian berhasil dikirim ke saluran tujuan.",
            'date' => $date,
            'summary' => $summary,
            'dispatched' => $dispatched,
        ];
    }

    /**
     * Sub-query user_id yang menjadi anggota aktif pada tenant tertentu.
     * Tabel users tidak memiliki kolom tenant_id; keanggotaan disimpan di tenant_users.
     */
    protected function tenantMemberIds(int $tenantId): \Illuminate\Database\Query\Builder
    {
        return DB::table('tenant_users')
            ->select('user_id')
            ->where('tenant_id', $tenantId)
            ->where('membership_status', 'active');
    }

    /**
     * Penerima default ringkasan: owner tenant, lalu anggota aktif paling berwenang.
     * Tidak pernah mengambil user dari tenant lain.
     */
    protected function resolveTenantOwner(int $tenantId): ?User
    {
        $ownerUserId = (int) (DB::table('tenants')->where('id', $tenantId)->value('owner_user_id') ?? 0);

        if ($ownerUserId > 0) {
            $owner = User::withoutGlobalScopes()
                ->whereIn('id', $this->tenantMemberIds($tenantId))
                ->find($ownerUserId);

            if ($owner) {
                return $owner;
            }
        }

        return User::withoutGlobalScopes()
            ->whereIn('id', $this->tenantMemberIds($tenantId))
            ->orderByRaw("CASE role WHEN 'owner' THEN 0 WHEN 'admin' THEN 1 ELSE 2 END")
            ->orderBy('id')
            ->first();
    }

    /**
     * Konfigurasi Jadwal Otomatis (Daily Scheduler Setup)
     */
    public function ensureScheduleConfigured(int $tenantId): ReportSchedule
    {
        // 1. Pastikan Kategori Laporan Penjualan ada
        $category = ReportCategory::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenantId, 'code' => 'SALES'],
            [
                'name' => 'Laporan Penjualan & Kasir',
                'description' => 'Kategori laporan pendapatan, transaksi POS, dan metrik kasir',
                'sort_order' => 1,
                'is_active' => true,
            ]
        );

        // 2. Pastikan Definisi Laporan Rekap Harian ada
        $definition = ReportDefinition::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenantId, 'code' => 'DAILY_EXECUTIVE_SUMMARY'],
            [
                'category_id' => $category->id,
                'name' => 'Ringkasan Eksekutif Harian (Daily Summary)',
                'description' => 'Laporan otomatis omzet, laba kotor, dan kas riil harian via WhatsApp & Email',
                'data_source' => 'analytics_daily_sales',
                'available_formats' => ['whatsapp', 'email', 'excel'],
                'parameters_schema' => ['branch_id' => 'optional', 'channel' => 'all|whatsapp|email'],
                'is_system' => true,
                'is_active' => true,
            ]
        );

        // 3. Pastikan Jadwal Harian Terkonfigurasi
        $schedule = ReportSchedule::withoutGlobalScopes()->firstOrCreate(
            [
                'tenant_id' => $tenantId,
                'report_definition_id' => $definition->id,
                'name' => 'Pengiriman Otomatis Tutup Toko Harian',
            ],
            [
                'frequency' => 'daily',
                'cron_expression' => '55 23 * * *',
                'format' => 'whatsapp',
                'parameters' => ['channel' => 'all'],
                'is_active' => true,
                'next_run_at' => Carbon::today()->setTime(23, 55),
            ]
        );

        return $schedule;
    }
}
