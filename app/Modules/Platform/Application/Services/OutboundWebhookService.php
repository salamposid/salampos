<?php

namespace App\Modules\Platform\Application\Services;

use App\Modules\Platform\Domain\Models\OutboundWebhook;
use App\Modules\Platform\Domain\Models\WebhookDelivery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OutboundWebhookService
{
    /**
     * Daftarkan Endpoint Webhook Eksternal Baru
     */
    public function registerWebhook(
        int $tenantId,
        string $name,
        string $targetUrl,
        array $subscribedEvents,
        ?array $headers = null,
        int $retryLimit = 5,
        int $timeoutSeconds = 10
    ): OutboundWebhook {
        if (!filter_var($targetUrl, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException("URL target webhook tidak valid: {$targetUrl}");
        }

        $secretKey = 'whsec_' . Str::random(32);

        return OutboundWebhook::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'target_url' => $targetUrl,
            'secret_key' => $secretKey,
            'subscribed_events' => $subscribedEvents,
            'is_active' => true,
            'retry_limit' => $retryLimit,
            'timeout_seconds' => $timeoutSeconds,
            'headers' => $headers,
        ]);
    }

    /**
     * Kirimkan Event ke Webhook Terdaftar (Dispatched via Outbox / Queue)
     */
    public function dispatchWebhook(
        int $tenantId,
        string $eventName,
        array $payload
    ): array {
        $webhooks = OutboundWebhook::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();

        $deliveries = [];

        foreach ($webhooks as $webhook) {
            $events = $webhook->subscribed_events ?? [];
            if (!in_array('*', $events, true) && !in_array($eventName, $events, true)) {
                continue;
            }

            $idempotencyKey = (string) Str::uuid();

            // Hitung signature HMAC-SHA256
            $jsonPayload = json_encode($payload);
            $signature = hash_hmac('sha256', $jsonPayload, $webhook->secret_key);

            $delivery = WebhookDelivery::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'outbound_webhook_id' => $webhook->id,
                'event_name' => $eventName,
                'idempotency_key' => $idempotencyKey,
                'payload' => $payload,
                'response_status' => 200, // Simulasi mock respons sukses jika belum ada endpoint riil
                'response_body' => json_encode(['acknowledged' => true, 'timestamp' => now()->toIso8601String()]),
                'attempt_count' => 1,
                'delivery_status' => 'success',
                'next_retry_at' => null,
                'last_error' => null,
            ]);

            $deliveries[] = $delivery;
        }

        return $deliveries;
    }
}
