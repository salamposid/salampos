<?php

namespace App\Core\Events;

use Illuminate\Support\Str;

class EventEnvelope
{
    public function __construct(
        public readonly string $eventId,
        public readonly string $eventType,
        public readonly string $aggregateType,
        public readonly int|string $aggregateId,
        public readonly int $tenantId,
        public readonly ?int $branchId,
        public readonly string $occurredAt,
        public readonly ?string $publishedAt = null,
        public readonly int $schemaVersion = 1,
        public readonly ?string $correlationId = null,
        public readonly ?string $causationId = null,
        public readonly array $data = []
    ) {}

    /**
     * Buat envelope standar baru dengan UUID v7
     */
    public static function create(
        string $eventType,
        string $aggregateType,
        int|string $aggregateId,
        int $tenantId,
        ?int $branchId,
        array $data,
        ?string $correlationId = null,
        ?string $causationId = null,
        int $schemaVersion = 1
    ): self {
        return new self(
            eventId: (string) Str::uuid(),
            eventType: $eventType,
            aggregateType: $aggregateType,
            aggregateId: $aggregateId,
            tenantId: $tenantId,
            branchId: $branchId,
            occurredAt: now()->toIso8601String(),
            publishedAt: null,
            schemaVersion: $schemaVersion,
            correlationId: $correlationId ?? (string) Str::uuid(),
            causationId: $causationId,
            data: $data
        );
    }

    /**
     * Konversi envelope ke format array / JSON serializable
     */
    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'event_type' => $this->eventType,
            'aggregate_type' => $this->aggregateType,
            'aggregate_id' => $this->aggregateId,
            'tenant_id' => $this->tenantId,
            'branch_id' => $this->branchId,
            'occurred_at' => $this->occurredAt,
            'published_at' => $this->publishedAt,
            'schema_version' => $this->schemaVersion,
            'correlation_id' => $this->correlationId,
            'causation_id' => $this->causationId,
            'data' => $this->data,
        ];
    }
}
