<?php

namespace App\Modules\CRM\Application\Services;

use Illuminate\Support\Facades\DB;

class CrmSettingsService
{
    public const SETTING_KEY = 'crm_loyalty_settings';

    public function __construct(
        protected LoyaltyPointService $loyaltyPointService
    ) {}

    public static function defaultTiers(): array
    {
        return [
            ['name' => 'Reguler', 'discountPercent' => 0, 'pointMultiplier' => 1, 'minPoints' => 0],
            ['name' => 'Silver', 'discountPercent' => 2, 'pointMultiplier' => 1.5, 'minPoints' => 150],
            ['name' => 'Gold', 'discountPercent' => 5, 'pointMultiplier' => 2, 'minPoints' => 500],
            ['name' => 'Reseller', 'discountPercent' => 8, 'pointMultiplier' => 1, 'minPoints' => 0],
        ];
    }

    public function getSettings(int $tenantId): array
    {
        $program = $this->loyaltyPointService->getActiveProgram($tenantId);

        $row = DB::table('tenant_settings')
            ->where('tenant_id', $tenantId)
            ->where('setting_key', self::SETTING_KEY)
            ->first();

        $stored = [];
        if ($row && !empty($row->setting_value)) {
            $decoded = json_decode((string) $row->setting_value, true);
            if (is_array($decoded)) {
                $stored = $decoded;
            }
        }

        return [
            'earnPerAmount' => (int) round((float) $program->points_per_amount ?: 10000),
            'pointValue' => (int) round((float) $program->redemption_value ?: 100),
            'minRedeemPoints' => isset($stored['minRedeemPoints']) ? (int) $stored['minRedeemPoints'] : 10,
            'showPointsOnReceipt' => isset($stored['showPointsOnReceipt']) ? (bool) $stored['showPointsOnReceipt'] : true,
            'tiers' => (isset($stored['tiers']) && is_array($stored['tiers']) && count($stored['tiers']) > 0)
                ? $stored['tiers']
                : self::defaultTiers(),
            'defaultPaymentTerms' => isset($stored['defaultPaymentTerms']) ? (int) $stored['defaultPaymentTerms'] : 14,
            'defaultCreditLimit' => isset($stored['defaultCreditLimit']) ? (int) $stored['defaultCreditLimit'] : 5000000,
            'minTempoTransaction' => isset($stored['minTempoTransaction']) ? (int) $stored['minTempoTransaction'] : 0,
            'maxUnpaidInvoices' => isset($stored['maxUnpaidInvoices']) ? (int) $stored['maxUnpaidInvoices'] : 5,
            'overdueGraceDays' => isset($stored['overdueGraceDays']) ? (int) $stored['overdueGraceDays'] : 0,
            'blockOverdueCredit' => isset($stored['blockOverdueCredit']) ? (bool) $stored['blockOverdueCredit'] : true,
            'resellerOnlyTempo' => isset($stored['resellerOnlyTempo']) ? (bool) $stored['resellerOnlyTempo'] : true,
            'requirePhoneForMember' => isset($stored['requirePhoneForMember']) ? (bool) $stored['requirePhoneForMember'] : true,
            'restrictResellerAndCreditToAdmin' => isset($stored['restrictResellerAndCreditToAdmin']) ? (bool) $stored['restrictResellerAndCreditToAdmin'] : true,
            'maxMemberTransactionsPerDay' => isset($stored['maxMemberTransactionsPerDay']) ? (int) $stored['maxMemberTransactionsPerDay'] : 5,
            'recipientMode' => in_array($stored['recipientMode'] ?? '', ['off', 'optional', 'required'], true)
                ? $stored['recipientMode']
                : 'optional',
        ];
    }

    public function saveSettings(int $tenantId, array $payload): array
    {
        $earnPerAmount = max(1000, (int) ($payload['earnPerAmount'] ?? 10000));
        $pointValue = max(1, (int) ($payload['pointValue'] ?? 100));
        $minRedeemPoints = max(0, (int) ($payload['minRedeemPoints'] ?? 10));
        $showPointsOnReceipt = (bool) ($payload['showPointsOnReceipt'] ?? true);
        $defaultPaymentTerms = max(0, (int) ($payload['defaultPaymentTerms'] ?? 14));
        $defaultCreditLimit = max(0, (int) ($payload['defaultCreditLimit'] ?? 5000000));
        $minTempoTransaction = max(0, (int) ($payload['minTempoTransaction'] ?? 0));
        $maxUnpaidInvoices = max(0, (int) ($payload['maxUnpaidInvoices'] ?? 5));
        $overdueGraceDays = max(0, (int) ($payload['overdueGraceDays'] ?? 0));
        $blockOverdueCredit = (bool) ($payload['blockOverdueCredit'] ?? true);
        $resellerOnlyTempo = (bool) ($payload['resellerOnlyTempo'] ?? true);
        $requirePhoneForMember = (bool) ($payload['requirePhoneForMember'] ?? true);
        $restrictResellerAndCreditToAdmin = (bool) ($payload['restrictResellerAndCreditToAdmin'] ?? true);
        $maxMemberTransactionsPerDay = max(0, (int) ($payload['maxMemberTransactionsPerDay'] ?? 5));
        $recipientMode = in_array($payload['recipientMode'] ?? '', ['off', 'optional', 'required'], true)
            ? $payload['recipientMode']
            : 'optional';

        $tiersInput = is_array($payload['tiers'] ?? null) && count($payload['tiers']) > 0
            ? $payload['tiers']
            : self::defaultTiers();

        $tiers = array_values(array_map(function ($t) {
            return [
                'name' => (string) ($t['name'] ?? 'Reguler'),
                'discountPercent' => min(100, max(0, (float) ($t['discountPercent'] ?? 0))),
                'pointMultiplier' => max(0.1, (float) ($t['pointMultiplier'] ?? 1)),
                'minPoints' => max(0, (int) ($t['minPoints'] ?? 0)),
            ];
        }, $tiersInput));

        $settingsData = [
            'earnPerAmount' => $earnPerAmount,
            'pointValue' => $pointValue,
            'minRedeemPoints' => $minRedeemPoints,
            'showPointsOnReceipt' => $showPointsOnReceipt,
            'tiers' => $tiers,
            'defaultPaymentTerms' => $defaultPaymentTerms,
            'defaultCreditLimit' => $defaultCreditLimit,
            'minTempoTransaction' => $minTempoTransaction,
            'maxUnpaidInvoices' => $maxUnpaidInvoices,
            'overdueGraceDays' => $overdueGraceDays,
            'blockOverdueCredit' => $blockOverdueCredit,
            'resellerOnlyTempo' => $resellerOnlyTempo,
            'requirePhoneForMember' => $requirePhoneForMember,
            'restrictResellerAndCreditToAdmin' => $restrictResellerAndCreditToAdmin,
            'maxMemberTransactionsPerDay' => $maxMemberTransactionsPerDay,
            'recipientMode' => $recipientMode,
        ];

        DB::transaction(function () use ($tenantId, $earnPerAmount, $pointValue, $settingsData) {
            $program = $this->loyaltyPointService->getActiveProgram($tenantId);
            $program->update([
                'points_per_amount' => $earnPerAmount,
                'redemption_value' => $pointValue,
            ]);

            DB::table('tenant_settings')->updateOrInsert(
                [
                    'tenant_id' => $tenantId,
                    'setting_key' => self::SETTING_KEY,
                ],
                [
                    'setting_value' => json_encode($settingsData, JSON_UNESCAPED_UNICODE),
                    'setting_type' => 'json',
                    'is_encrypted' => false,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        });

        return $settingsData;
    }
}
