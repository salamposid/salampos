<?php

namespace App\Modules\Omnichannel\Support;

use Illuminate\Validation\ValidationException;

class IndonesianPhoneNormalizer
{
    /**
     * Normalize Indonesian mobile phone input into canonical `08xxxxxxxxxx` format.
     * Returns null when invalid instead of throwing.
     */
    public static function tryNormalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[a-zA-Z]/', $trimmed)) {
            return null;
        }

        // Only allow digits, optional leading '+', and common separators (space, '-', '(', ')', '.')
        if (!preg_match('/^\+?[\d\s\-\(\)\.]+$/', $trimmed)) {
            return null;
        }

        $digits = preg_replace('/[^\d]/', '', $trimmed);
        if (!is_string($digits) || $digits === '') {
            return null;
        }

        if (str_starts_with($digits, '62')) {
            $digits = '0' . substr($digits, 2);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '0' . $digits;
        }

        // Indonesian mobile numbers: 08 + [1-9] + 7..11 more digits (total 10..14 digits)
        if (!preg_match('/^08[1-9]\d{7,11}$/', $digits)) {
            return null;
        }

        return $digits;
    }

    /**
     * Normalize Indonesian phone number or throw a 422 ValidationException.
     */
    public static function normalize(?string $raw, string $field = 'customer_phone'): string
    {
        $normalized = self::tryNormalize($raw);
        if ($normalized === null) {
            throw ValidationException::withMessages([
                $field => 'Format nomor telepon tidak valid. Gunakan nomor HP Indonesia yang valid (mis. 081234567890 atau +6281234567890).',
            ]);
        }

        return $normalized;
    }
}
