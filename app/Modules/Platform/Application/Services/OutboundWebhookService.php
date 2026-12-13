<?php

namespace App\Modules\Platform\Application\Services;

use App\Modules\Platform\Domain\Models\OutboundWebhook;
use App\Modules\Platform\Domain\Models\WebhookDelivery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OutboundWebhookService
{
    private const FORBIDDEN_HEADERS = [
        'host',
        'authorization',
        'cookie',
        'set-cookie',
        'content-length',
        'transfer-encoding',
        'connection',
        'proxy-authorization',
        'x-forwarded-for',
        'x-real-ip',
    ];

    /**
     * Validasi URL webhook terhadap risiko SSRF (skema, hostname internal, dan range IP privat/loopback/link-local).
     */
    public function assertSafeWebhookUrl(string $targetUrl): void
    {
        if (!filter_var($targetUrl, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException("URL target webhook tidak valid: {$targetUrl}");
        }

        $parts = parse_url($targetUrl);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('URL target webhook tidak dapat diparsing.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowedSchemes = app()->environment('production') ? ['https'] : ['https', 'http'];
        if (!in_array($scheme, $allowedSchemes, true)) {
            throw new InvalidArgumentException('Skema URL webhook harus menggunakan HTTPS.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('URL webhook tidak boleh mengandung kredensial user/password.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Hostname internal/localhost tidak diizinkan untuk webhook.');
        }

        $isPublicIp = static fn (string $ip): bool => filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!$isPublicIp($host)) {
                throw new InvalidArgumentException('Alamat IP privat, loopback, atau link-local tidak diizinkan.');
            }
            return;
        }

        $resolvedIps = [];
        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) {
            $resolvedIps = array_merge($resolvedIps, $ipv4);
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6'])) {
                        $resolvedIps[] = $rec['ipv6'];
                    }
                }
            }
        }

        if (empty($resolvedIps)) {
            throw new InvalidArgumentException("Hostname webhook tidak dapat di-resolve: {$host}");
        }

        foreach ($resolvedIps as $ip) {
            if (!$isPublicIp((string) $ip)) {
                throw new InvalidArgumentException('Target webhook mengarah ke alamat IP privat atau terlarang.');
            }
        }
    }

    /**
     * Sanitasi header kustom agar tidak menyuntikkan header sensitif (Host, Authorization, Cookie).
     */
    public function sanitizeHeaders(?array $headers): ?array
    {
        if (!is_array($headers) || empty($headers)) {
            return null;
        }

        $clean = [];
        foreach ($headers as $key => $value) {
            $name = trim((string) $key);
            if ($name === '' || !preg_match('/^[A-Za-z0-9\-]+$/', $name)) {
                continue;
            }
            if (in_array(strtolower($name), self::FORBIDDEN_HEADERS, true)) {
                throw new InvalidArgumentException("Header '{$name}' tidak diizinkan pada webhook.");
            }
            if (is_scalar($value)) {
                $clean[$name] = str_replace(["\r", "\n"], '', (string) $value);
            }
        }

        return empty($clean) ? null : $clean;
    }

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
        $this->assertSafeWebhookUrl($targetUrl);
        $cleanHeaders = $this->sanitizeHeaders($headers);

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
            'headers' => $cleanHeaders,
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
            $jsonPayload = json_encode($payload, JSON_THROW_ON_ERROR);
            $signature = hash_hmac('sha256', $jsonPayload, (string) $webhook->secret_key);

            $customHeaders = $this->sanitizeHeaders(is_array($webhook->headers) ? $webhook->headers : null) ?? [];
            $headers = array_merge(
                $customHeaders,
                [
                    'Content-Type' => 'application/json',
                    'X-SalamPOS-Event' => $eventName,
                    'X-SalamPOS-Signature' => $signature,
                    'X-SalamPOS-Idempotency-Key' => $idempotencyKey,
                ]
            );

            $timeout = max(1, (int) ($webhook->timeout_seconds ?? 10));
            $retryLimit = max(1, (int) ($webhook->retry_limit ?? 5));

            $responseStatus = 0;
            $responseBody = null;
            $deliveryStatus = 'failed';
            $nextRetryAt = null;
            $lastError = null;

            // API-03 + Anti-SSRF + Anti-DNS-Rebinding: Re-validasi target_url & sematkan IP tervalidasi via CURLOPT_RESOLVE
            try {
                $targetUrl = (string) $webhook->target_url;
                $this->assertSafeWebhookUrl($targetUrl);

                $client = Http::withoutRedirecting()->timeout($timeout)->withHeaders($headers);
                $urlParts = parse_url($targetUrl);
                $host = is_array($urlParts) ? strtolower(trim((string) ($urlParts['host'] ?? ''), '[]')) : '';
                $scheme = is_array($urlParts) ? strtolower((string) ($urlParts['scheme'] ?? 'https')) : 'https';
                $port = is_array($urlParts) && isset($urlParts['port'])
                    ? (int) $urlParts['port']
                    : ($scheme === 'http' ? 80 : 443);

                if ($host !== '' && !filter_var($host, FILTER_VALIDATE_IP)) {
                    $resolvedIps = @gethostbynamel($host);
                    if (is_array($resolvedIps) && !empty($resolvedIps[0]) && defined('CURLOPT_RESOLVE')) {
                        $client = $client->withOptions([
                            'curl' => [
                                CURLOPT_RESOLVE => ["{$host}:{$port}:{$resolvedIps[0]}"],
                            ],
                        ]);
                    }
                }

                $response = $client
                    ->withBody($jsonPayload, 'application/json')
                    ->post($targetUrl);

                $responseStatus = $response->status();
                $responseBody = substr((string) $response->body(), 0, 10000);

                if ($response->successful()) {
                    $deliveryStatus = 'success';
                } else {
                    $deliveryStatus = (1 < $retryLimit) ? 'retrying' : 'failed';
                    $nextRetryAt = ($deliveryStatus === 'retrying') ? Carbon::now()->addMinutes(2) : null;
                    $lastError = "HTTP {$responseStatus} dari endpoint webhook.";
                }
            } catch (\Throwable $e) {
                $responseStatus = 0;
                $deliveryStatus = (1 < $retryLimit) ? 'retrying' : 'failed';
                $nextRetryAt = ($deliveryStatus === 'retrying') ? Carbon::now()->addMinutes(2) : null;
                $lastError = substr($e->getMessage(), 0, 1000);
            }

            $delivery = WebhookDelivery::withoutGlobalScopes()->create([
                'tenant_id' => $tenantId,
                'outbound_webhook_id' => $webhook->id,
                'event_name' => $eventName,
                'idempotency_key' => $idempotencyKey,
                'payload' => $payload,
                'response_status' => $responseStatus,
                'response_body' => $responseBody,
                'attempt_count' => 1,
                'delivery_status' => $deliveryStatus,
                'next_retry_at' => $nextRetryAt,
                'last_error' => $lastError,
            ]);

            $deliveries[] = $delivery;
        }

        return $deliveries;
    }

    /**
     * Proses ulang pengiriman webhook berstatus 'retrying' yang sudah memasuki jadwal next_retry_at.
     */
    public function retryPendingDeliveries(int $limit = 50): array
    {
        $deliveries = WebhookDelivery::withoutGlobalScopes()
            ->where('delivery_status', 'retrying')
            ->where(function ($q) {
                $q->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', Carbon::now());
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $succeeded = 0;
        $retried = 0;
        $failed = 0;

        foreach ($deliveries as $delivery) {
            // Atomic lease claim agar worker paralel tidak memproses delivery yang sama dua kali
            $now = Carbon::now();
            $claimed = WebhookDelivery::withoutGlobalScopes()
                ->where('id', $delivery->id)
                ->where('delivery_status', 'retrying')
                ->where(function ($q) use ($now) {
                    $q->whereNull('next_retry_at')
                        ->orWhere('next_retry_at', '<=', $now);
                })
                ->update([
                    'next_retry_at' => $now->copy()->addMinutes(5),
                    'updated_at' => $now,
                ]);

            if ($claimed === 0) {
                continue;
            }

            $webhook = OutboundWebhook::withoutGlobalScopes()
                ->where('tenant_id', $delivery->tenant_id)
                ->where('id', $delivery->outbound_webhook_id)
                ->where('is_active', true)
                ->first();

            if (!$webhook) {
                $delivery->update([
                    'delivery_status' => 'failed',
                    'next_retry_at' => null,
                    'last_error' => 'Webhook tidak aktif atau telah dihapus.',
                ]);
                $failed++;
                continue;
            }

            $attemptCount = (int) $delivery->attempt_count + 1;
            $retryLimit = max(1, (int) ($webhook->retry_limit ?? 5));
            $timeout = max(1, (int) ($webhook->timeout_seconds ?? 10));
            $payload = is_array($delivery->payload) ? $delivery->payload : [];
            $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $signature = hash_hmac('sha256', (string) $jsonPayload, (string) $webhook->secret_key);
            $headers = array_merge(
                $this->sanitizeCustomHeaders(is_array($webhook->headers) ? $webhook->headers : []),
                [
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'SalamPOS-Webhook-Engine/2.0',
                    'X-SalamPOS-Event' => (string) $delivery->event_name,
                    'X-SalamPOS-Signature' => $signature,
                    'X-SalamPOS-Idempotency-Key' => (string) $delivery->idempotency_key,
                ]
            );

            $responseStatus = 0;
            $responseBody = null;
            $deliveryStatus = 'failed';
            $nextRetryAt = null;
            $lastError = null;

            try {
                $targetUrl = (string) $webhook->target_url;
                $this->assertSafeWebhookUrl($targetUrl);

                $client = Http::withoutRedirecting()->timeout($timeout)->withHeaders($headers);
                $urlParts = parse_url($targetUrl);
                $host = is_array($urlParts) ? strtolower(trim((string) ($urlParts['host'] ?? ''), '[]')) : '';
                $scheme = is_array($urlParts) ? strtolower((string) ($urlParts['scheme'] ?? 'https')) : 'https';
                $port = is_array($urlParts) && isset($urlParts['port'])
                    ? (int) $urlParts['port']
                    : ($scheme === 'http' ? 80 : 443);

                if ($host !== '' && !filter_var($host, FILTER_VALIDATE_IP)) {
                    $resolvedIps = @gethostbynamel($host);
                    if (is_array($resolvedIps) && !empty($resolvedIps[0]) && defined('CURLOPT_RESOLVE')) {
                        $client = $client->withOptions([
                            'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$resolvedIps[0]}"]],
                        ]);
                    }
                }

                $response = $client->withBody((string) $jsonPayload, 'application/json')->post($targetUrl);
                $responseStatus = $response->status();
                $responseBody = substr((string) $response->body(), 0, 10000);

                if ($response->successful()) {
                    $deliveryStatus = 'success';
                    $succeeded++;
                } else {
                    $canRetry = $attemptCount < $retryLimit;
                    $deliveryStatus = $canRetry ? 'retrying' : 'failed';
                    $backoffMinutes = min(60, (int) pow(2, max(1, $attemptCount)));
                    $nextRetryAt = $canRetry ? Carbon::now()->addMinutes($backoffMinutes) : null;
                    $lastError = "HTTP {$responseStatus} dari endpoint webhook.";
                    $canRetry ? $retried++ : $failed++;
                }
            } catch (\Throwable $e) {
                $canRetry = $attemptCount < $retryLimit;
                $deliveryStatus = $canRetry ? 'retrying' : 'failed';
                $backoffMinutes = min(60, (int) pow(2, max(1, $attemptCount)));
                $nextRetryAt = $canRetry ? Carbon::now()->addMinutes($backoffMinutes) : null;
                $lastError = substr($e->getMessage(), 0, 1000);
                $canRetry ? $retried++ : $failed++;
            }

            $delivery->update([
                'attempt_count' => $attemptCount,
                'response_status' => $responseStatus,
                'response_body' => $responseBody,
                'delivery_status' => $deliveryStatus,
                'next_retry_at' => $nextRetryAt,
                'last_error' => $lastError,
            ]);
        }

        return [
            'processed' => $deliveries->count(),
            'succeeded' => $succeeded,
            'retried' => $retried,
            'failed' => $failed,
        ];
    }
}
