<?php

namespace Tests\Feature;

use App\Modules\Omnichannel\Domain\Models\SalesChannelAccount;
use App\Modules\Platform\Application\Services\OutboundWebhookService;
use App\Modules\Platform\Domain\Models\OutboundWebhook;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use Tests\TestCase;

class Sprint1SecurityHotfixTest extends TestCase
{
    use DatabaseTransactions;

    public function test_1_models_hide_sensitive_secrets_and_safely_encrypt_tokens(): void
    {
        $account = new SalesChannelAccount([
            'tenant_id' => 1,
            'sales_channel_id' => 1,
            'account_name' => 'Shopee Test',
            'auth_token' => 'secret-auth-token-1234',
            'refresh_token' => 'secret-refresh-5678',
        ]);

        $serializedAccount = $account->toArray();
        $this->assertArrayNotHasKey('auth_token', $serializedAccount);
        $this->assertArrayNotHasKey('refresh_token', $serializedAccount);
        $this->assertSame('secret-auth-token-1234', $account->auth_token);

        // Raw attribute stored in model must be encrypted, not plaintext
        $rawAttributes = $account->getAttributes();
        $this->assertNotSame('secret-auth-token-1234', $rawAttributes['auth_token']);
        $this->assertSame('secret-auth-token-1234', Crypt::decryptString($rawAttributes['auth_token']));

        // Legacy plaintext row compatibility
        $legacyAccount = new SalesChannelAccount();
        $legacyAccount->setRawAttributes([
            'auth_token' => 'legacy-plaintext-token',
        ]);
        $this->assertSame('legacy-plaintext-token', $legacyAccount->auth_token);

        $webhook = new OutboundWebhook([
            'tenant_id' => 1,
            'name' => 'Test Hook',
            'target_url' => 'https://example.com/webhook',
            'secret_key' => 'whsec_test_secret_999',
        ]);

        $serializedWebhook = $webhook->toArray();
        $this->assertArrayNotHasKey('secret_key', $serializedWebhook);
        $this->assertSame('whsec_test_secret_999', $webhook->secret_key);
        $this->assertNotSame('whsec_test_secret_999', $webhook->getAttributes()['secret_key']);
    }

    public function test_2_outbound_webhook_service_blocks_ssrf_targets_and_forbidden_headers(): void
    {
        $service = app(OutboundWebhookService::class);

        $blockedUrls = [
            'http://127.0.0.1:8080/hook',
            'http://169.254.169.254/latest/meta-data',
            'http://10.0.0.5/internal',
            'http://192.168.1.10/admin',
            'http://localhost/api/internal',
        ];

        foreach ($blockedUrls as $url) {
            $threw = false;
            try {
                $service->assertSafeWebhookUrl($url);
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Expected SSRF URL to be blocked: {$url}");
        }

        $this->expectException(InvalidArgumentException::class);
        $service->sanitizeHeaders([
            'Authorization' => 'Bearer evil',
            'X-Custom' => 'ok',
        ]);
    }

    public function test_3_midtrans_webhook_rejects_callback_token_fallthrough(): void
    {
        Config::set('services.midtrans.server_key', 'midtrans-secret-key');

        $response = $this->postJson('/api/v2/platform/billing/webhook/midtrans', [
            'order_id' => 'INV-NON-EXISTENT',
            'status_code' => '200',
            'gross_amount' => '100000',
            'transaction_status' => 'settlement',
            'signature_key' => 'invalid-signature',
        ], [
            'X-CALLBACK-TOKEN' => 'midtrans-secret-key',
        ]);

        $response->assertStatus(401);
        $response->assertJsonPath('error_code', 'ERR_INVALID_WEBHOOK_SIGNATURE');
    }
}
