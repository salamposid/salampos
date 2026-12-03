<?php

namespace App\Core\Outbox;

use App\Core\Events\EventEnvelope;
use Illuminate\Support\Facades\DB;

class OutboxService
{
    /**
     * Rekam event bisnis ke tabel integration_outbox secara transaksional
     */
    public function record(EventEnvelope $envelope): void
    {
        DB::table('integration_outbox')->insert([
            'event_id' => $envelope->eventId,
            'event_type' => $envelope->eventType,
            'aggregate_type' => $envelope->aggregateType,
            'aggregate_id' => (string) $envelope->aggregateId,
            'tenant_id' => $envelope->tenantId,
            'branch_id' => $envelope->branchId,
            'payload' => json_encode($envelope->toArray(), JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
