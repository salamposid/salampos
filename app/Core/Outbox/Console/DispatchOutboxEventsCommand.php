<?php

namespace App\Core\Outbox\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

class DispatchOutboxEventsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'outbox:dispatch {--batch-size=100 : Jumlah event per batch} {--max-attempts=5 : Maksimum percobaan sebelum ditandai gagal}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Dispatch pending integration outbox events to Laravel event bus / queues';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $batchSize = (int) $this->option('batch-size');
        $maxAttempts = (int) $this->option('max-attempts');

        // API-02: Pulihkan event 'processing' yang macet (>10 menit) akibat worker mati mendadak
        DB::table('integration_outbox')
            ->where('status', 'processing')
            ->where('updated_at', '<', now()->subMinutes(10))
            ->where('attempts', '<', $maxAttempts)
            ->update([
                'status' => 'pending',
                'updated_at' => now(),
            ]);

        // Ambil pending events yang belum melampaui max attempts
        $events = DB::table('integration_outbox')
            ->where('status', 'pending')
            ->where('attempts', '<', $maxAttempts)
            ->orderBy('id', 'asc')
            ->limit($batchSize)
            ->get();

        if ($events->isEmpty()) {
            $this->info('No pending outbox events to dispatch.');
            return self::SUCCESS;
        }

        $this->info(sprintf('Dispatching %d outbox event(s)...', $events->count()));

        $dispatchedCount = 0;
        $failedCount = 0;

        foreach ($events as $event) {
            // API-02: Claim event secara atomik — hanya lanjutkan jika baris benar-benar ter-update oleh worker ini
            $claimed = DB::table('integration_outbox')
                ->where('id', $event->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'processing',
                    'updated_at' => now(),
                ]);

            if ($claimed === 0) {
                continue;
            }

            try {
                $payload = json_decode($event->payload, true, 512, JSON_THROW_ON_ERROR);

                // Dispatch generic event ke Laravel Event Bus
                Event::dispatch($event->event_type, [$payload]);

                // Update outbox status ke published
                DB::table('integration_outbox')
                    ->where('id', $event->id)
                    ->update([
                        'status' => 'published',
                        'published_at' => now(),
                        'updated_at' => now(),
                    ]);

                $dispatchedCount++;
            } catch (\Throwable $e) {
                $failedCount++;
                $attempts = $event->attempts + 1;
                $newStatus = ($attempts >= $maxAttempts) ? 'failed' : 'pending';

                DB::table('integration_outbox')
                    ->where('id', $event->id)
                    ->update([
                        'status' => $newStatus,
                        'attempts' => $attempts,
                        'error_message' => substr($e->getMessage() . "\n" . $e->getTraceAsString(), 0, 65535),
                        'updated_at' => now(),
                    ]);

                Log::error(sprintf('Failed to dispatch outbox event #%d [%s]: %s', $event->id, $event->event_type, $e->getMessage()));
            }
        }

        $this->info(sprintf('Finished: %d dispatched, %d failed.', $dispatchedCount, $failedCount));

        return self::SUCCESS;
    }
}
