<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

/*
|--------------------------------------------------------------------------
| SalamPOS 2.0 Background Task Scheduler
|--------------------------------------------------------------------------
| Menjalankan Transactional Outbox Worker untuk asynchronous domain events
| serta agregasi laporan Business Intelligence (CQRS).
*/

// Dispatch Transactional Outbox Events setiap menit (idempotent, no overlap)
Schedule::command('outbox:dispatch --batch-size=50')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// Agregasi Proyeksi Analitik & BI Harian secara berkala
Schedule::command('reporting:refresh')
    ->hourly()
    ->withoutOverlapping();

// Pengiriman Ringkasan Eksekutif Harian (WhatsApp & Email Owner) saat tutup toko / akhir hari
Schedule::command('reports:send-daily-summary')
    ->dailyAt('23:55')
    ->withoutOverlapping()
    ->runInBackground();

// Backup database penuh harian SalamPOS (mengikuti konfigurasi di Platform Console)
Schedule::command('salampos:backup --type=scheduled')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->runInBackground();

// Proses kedaluwarsa otomatis untuk invoice, add-on, dan subscription tanpa menghapus data
Schedule::command('saas:process-expirations')
    ->hourly()
    ->withoutOverlapping();

// Retry pengiriman webhook yang berstatus retrying dengan exponential backoff
Artisan::command('webhooks:retry {--limit=50}', function () {
    $limit = max(1, (int) $this->option('limit'));
    $stats = app(\App\Modules\Platform\Application\Services\OutboundWebhookService::class)->retryPendingDeliveries($limit);
    $this->info("Webhooks retried: processed={$stats['processed']}, succeeded={$stats['succeeded']}, retrying={$stats['retried']}, failed={$stats['failed']}");
})->purpose('Retry pending outbound webhook deliveries');

Schedule::command('webhooks:retry --limit=50')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

// Rekonsiliasi berkala pemakaian storage dan transaksi bulanan seluruh tenant secara bertahap & idempoten
Schedule::command('saas:reconcile-capacities --chunk=50 --max-seconds=300')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->runInBackground();

// Pelepasan otomatis reservasi stok pesanan online yang melewati TTL agar stok POS tidak terkunci permanen
Schedule::command('inventory:release-expired-reservations --limit=200')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

