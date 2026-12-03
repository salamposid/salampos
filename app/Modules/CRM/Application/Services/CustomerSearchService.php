<?php

namespace App\Modules\CRM\Application\Services;

use App\Core\Support\PhoneNumber;
use App\Modules\CRM\Domain\Models\Customer;
use Illuminate\Support\Collection;

class CustomerSearchService
{
    /**
     * Pencarian cepat multi-identifier pelanggan kasir (< 50ms)
     */
    public function search(int $tenantId, string $query, int $limit = 10): Collection
    {
        $term = trim($query);
        if (empty($term)) {
            return collect();
        }

        $builder = Customer::withoutGlobalScopes()
            ->with([
                'groups:id,group_code,group_name',
                'creditProfile',
                'loyaltyAccount',
                'recipients:id,customer_id,name,phone,notes',
            ])
            ->where('tenant_id', $tenantId)
            ->where('is_active', true);

        // 1. Jika tepat 4 digit angka, gunakan indeks khusus phone_last4
        if (preg_match('/^\d{4}$/', $term)) {
            $results = (clone $builder)->where('phone_last4', $term)->limit($limit)->get();
            if ($results->isNotEmpty()) {
                return $results;
            }
        }

        // 2. Jika input mengandung nomor telepon (mis. +62 851-1992-2949, 0851..., 62851...)
        $digitsOnly = preg_replace('/\D/', '', $term) ?? '';
        if (strlen($digitsOnly) >= 5 && preg_match('/^[\d+\-\s().]+$/', $term)) {
            $normalizedE164 = PhoneNumber::normalizeE164($term);
            $e164Digits = $normalizedE164 ? ltrim($normalizedE164, '+') : $digitsOnly;

            $results = (clone $builder)
                ->where(function ($q) use ($digitsOnly, $e164Digits, $normalizedE164) {
                    $q->where('phone', 'like', "%{$digitsOnly}%")
                        ->orWhere('phone', 'like', "%{$e164Digits}%");
                    if ($normalizedE164) {
                        $q->orWhere('phone', 'like', "%{$normalizedE164}%");
                    }
                })
                ->limit($limit)
                ->get();
            if ($results->isNotEmpty()) {
                return $results;
            }
        }

        // 3. Pencarian berdasarkan id, customer_code, identity_number, email, atau nama
        return $builder->where(function ($q) use ($term) {
            if (is_numeric($term)) {
                $q->where('id', (int) $term)
                    ->orWhere('customer_code', 'like', "%{$term}%");
            } else {
                $q->where('customer_code', 'like', "%{$term}%");
            }
            $q->orWhere('identity_number', $term)
                ->orWhere('email', $term)
                ->orWhere('name', 'like', "%{$term}%")
                ->orWhere('display_name', 'like', "%{$term}%");
        })->limit($limit)->get();
    }
}
