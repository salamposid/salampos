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

