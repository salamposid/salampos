<?php

namespace App\Console\Commands;

use App\Modules\Reporting\Application\Services\DailyExecutiveSummaryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendDailyExecutiveSummaryCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reports:send-daily-summary
                            {--tenant= : ID Tenant spesifik}
                            {--branch= : ID Cabang spesifik}
                            {--date= : Tanggal evaluasi (YYYY-MM-DD), default hari ini}
                            {--channel=all : Saluran pengiriman: all, whatsapp, email}
                            {--target= : Nomor WA atau Email tujuan manual}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Kirim ringkasan eksekutif harian (omzet, laba kotor, kas riil) ke WhatsApp & Email Owner saat tutup toko';

    /**
     * Execute the console command.
     */
    public function handle(DailyExecutiveSummaryService $summaryService): int
    {
        $tenantOpt = $this->option('tenant');
        $branchOpt = $this->option('branch') ? (int) $this->option('branch') : null;
        $dateOpt = $this->option('date');
        $channel = $this->option('channel') ?? 'all';
        $target = $this->option('target');

        $this->info("🚀 Memulai pengiriman Ringkasan Eksekutif Harian SalamPOS...");

        $tenants = [];
        if ($tenantOpt) {
            $tenants = DB::table('tenants')->where('id', (int) $tenantOpt)->get();
        } else {
            $tenants = DB::table('tenants')->where('status', 'active')->get();
        }

        if ($tenants->isEmpty()) {
            $this->warn("⚠️ Tidak ada tenant aktif ditemukan.");
            return Command::SUCCESS;
        }

        $processedCount = 0;

        foreach ($tenants as $t) {
            $this->line("• Memproses Tenant #{$t->id}: {$t->name}...");

            try {
                $summaryService->ensureScheduleConfigured($t->id);

                $res = $summaryService->dispatchSummary(
                    tenantId: $t->id,
                    targetDate: $dateOpt,
                    branchId: $branchOpt,
                    channel: $channel,
                    customTarget: $target
                );

                $kpis = $res['summary']['kpis'];
                $this->info("  ✓ Berhasil dikirim! Omzet: Rp " . number_format($kpis['net_sales'], 0, ',', '.') . " ({$kpis['total_orders']} order).");
                $processedCount++;
            } catch (\Throwable $e) {
                $this->error("  ⨯ Gagal mengirim untuk Tenant #{$t->id}: " . $e->getMessage());
            }
        }

        $this->info("✅ Selesai memproses {$processedCount} tenant.");
        return Command::SUCCESS;
    }
}
