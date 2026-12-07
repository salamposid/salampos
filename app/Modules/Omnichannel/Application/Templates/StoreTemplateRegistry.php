<?php

namespace App\Modules\Omnichannel\Application\Templates;

use App\Modules\Omnichannel\Domain\Models\OnlineStore;
use Illuminate\Support\Str;

class StoreTemplateRegistry
{
    public const FALLBACK_TEMPLATE_KEY = 'default';

    /**
     * Developer-managed registry of available storefront templates.
     * Add new templates here without modifying transaction or engine logic.
     *
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        return [
            'default' => [
                'key' => 'default',
                'name' => 'Default / Classic',
                'description' => 'Desain etalase klasik SalamPOS yang bersih, responsif, dan teruji untuk UMKM.',
                'version' => '1.0.0',
                'supported_versions' => ['1.0.0'],
                'category' => 'general',
                'supported_features' => [
                    'catalog',
                    'category_filter',
                    'search',
                    'cart',
                    'pickup',
                    'delivery',
                    'whatsapp_confirm',
                ],
                'default_configuration' => [
                    'logo_url' => null,
                    'banner_url' => null,
                    'primary_color' => '#0D9488',
                    'secondary_color' => '#0F766E',
                    'font_preference' => 'sans',
                    'product_card_style' => 'rounded',
                    'header_style' => 'sticky',
                    'footer_style' => 'minimal',
                    'section_visibility' => [
                        'store_info' => true,
                        'categories' => true,
                        'search' => true,
                        'footer' => true,
                    ],
                ],
                'customizable_fields' => [
                    'logo_url' => ['type' => 'image_url'],
                    'banner_url' => ['type' => 'image_url'],
                    'primary_color' => ['type' => 'hex_color'],
                    'secondary_color' => ['type' => 'hex_color'],
                    'font_preference' => ['type' => 'enum', 'allowed' => ['sans', 'serif', 'mono']],
                    'product_card_style' => ['type' => 'enum', 'allowed' => ['rounded', 'compact', 'bordered']],
                    'header_style' => ['type' => 'enum', 'allowed' => ['sticky', 'static']],
                    'footer_style' => ['type' => 'enum', 'allowed' => ['minimal', 'detailed']],
                    'section_visibility' => [
                        'type' => 'boolean_map',
                        'allowed_keys' => ['store_info', 'categories', 'search', 'footer'],
                    ],
                ],
            ],
            'modern_minimalist' => [
                'key' => 'modern_minimalist',
                'name' => 'Modern / Minimalist',
                'description' => 'Tata letak etalase modern dengan fokus visual produk, ruang putih lega, dan navigasi ringkas.',
                'version' => '1.0.0',
                'supported_versions' => ['1.0.0'],
                'category' => 'modern',
                'supported_features' => [
                    'catalog',
                    'category_filter',
                    'search',
                    'cart',
                    'pickup',
                    'delivery',
                    'whatsapp_confirm',
                ],
                'default_configuration' => [
                    'logo_url' => null,
                    'banner_url' => null,
                    'primary_color' => '#0F172A',
                    'secondary_color' => '#0D9488',
                    'font_preference' => 'sans',
                    'product_card_style' => 'bordered',
                    'header_style' => 'sticky',
                    'footer_style' => 'minimal',
                    'section_visibility' => [
                        'hero_banner' => true,
                        'store_info' => true,
                        'categories' => true,
                        'search' => true,
                        'footer' => true,
                    ],
                ],
                'customizable_fields' => [
                    'logo_url' => ['type' => 'image_url'],
                    'banner_url' => ['type' => 'image_url'],
                    'primary_color' => ['type' => 'hex_color'],
                    'secondary_color' => ['type' => 'hex_color'],
                    'font_preference' => ['type' => 'enum', 'allowed' => ['sans', 'serif', 'mono']],
                    'product_card_style' => ['type' => 'enum', 'allowed' => ['bordered', 'rounded', 'compact']],
                    'header_style' => ['type' => 'enum', 'allowed' => ['sticky', 'static']],
                    'footer_style' => ['type' => 'enum', 'allowed' => ['minimal', 'detailed']],
                    'section_visibility' => [
                        'type' => 'boolean_map',
                        'allowed_keys' => ['hero_banner', 'store_info', 'categories', 'search', 'footer'],
                    ],
                ],
            ],
            'modern_commerce' => [
                'key' => 'modern_commerce',
                'name' => 'Modern Commerce',
                'description' => 'Etalase modern, visual, dan ekspresif dengan hero brand-first serta kartu produk dominan foto.',
                'version' => '1.0.0',
                'supported_versions' => ['1.0.0'],
                'category' => 'modern',
                'supported_features' => [
                    'catalog',
                    'category_filter',
                    'search',
                    'cart',
                    'pickup',
                    'delivery',
                    'whatsapp_confirm',
                ],
                'default_configuration' => [
                    'logo_url' => null,
                    'banner_url' => null,
                    'primary_color' => '#0D9488',
                    'secondary_color' => '#115E59',
                    'font_preference' => 'sans',
                    'product_card_style' => 'rounded',
                    'header_style' => 'sticky',
                    'footer_style' => 'detailed',
                    'section_visibility' => [
                        'hero_banner' => true,
                        'store_info' => true,
                        'categories' => true,
                        'search' => true,
                        'footer' => true,
                    ],
                ],
                'customizable_fields' => [
                    'logo_url' => ['type' => 'image_url'],
                    'banner_url' => ['type' => 'image_url'],
                    'primary_color' => ['type' => 'hex_color'],
                    'secondary_color' => ['type' => 'hex_color'],
                    'font_preference' => ['type' => 'enum', 'allowed' => ['sans', 'serif', 'mono']],
                    'product_card_style' => ['type' => 'enum', 'allowed' => ['rounded', 'compact', 'bordered']],
                    'header_style' => ['type' => 'enum', 'allowed' => ['sticky', 'static']],
                    'footer_style' => ['type' => 'enum', 'allowed' => ['minimal', 'detailed']],
                    'section_visibility' => [
                        'type' => 'boolean_map',
                        'allowed_keys' => ['hero_banner', 'store_info', 'categories', 'search', 'footer'],
                    ],
                ],
            ],
            'grocery_market' => [
                'key' => 'grocery_market',
                'name' => 'Grocery Market',
                'description' => 'Tata letak belanja cepat dan padat untuk minimarket, toko sembako, dan kebutuhan harian dengan kontrol kuantitas langsung.',
                'version' => '1.0.0',
                'supported_versions' => ['1.0.0'],
                'category' => 'grocery',
                'supported_features' => [
                    'catalog',
                    'category_filter',
                    'search',
                    'cart',
                    'pickup',
                    'delivery',
                    'whatsapp_confirm',
                ],
                'default_configuration' => [
                    'logo_url' => null,
                    'banner_url' => null,
                    'primary_color' => '#0D9488',
                    'secondary_color' => '#0F766E',
                    'font_preference' => 'sans',
                    'product_card_style' => 'compact',
                    'header_style' => 'sticky',
                    'footer_style' => 'minimal',
                    'section_visibility' => [
                        'hero_banner' => true,
                        'store_info' => true,
                        'categories' => true,
                        'search' => true,
                        'footer' => true,
                    ],
                ],
                'customizable_fields' => [
                    'logo_url' => ['type' => 'image_url'],
                    'banner_url' => ['type' => 'image_url'],
                    'primary_color' => ['type' => 'hex_color'],
                    'secondary_color' => ['type' => 'hex_color'],
                    'font_preference' => ['type' => 'enum', 'allowed' => ['sans', 'serif', 'mono']],
                    'product_card_style' => ['type' => 'enum', 'allowed' => ['compact', 'rounded', 'bordered']],
                    'header_style' => ['type' => 'enum', 'allowed' => ['sticky', 'static']],
                    'footer_style' => ['type' => 'enum', 'allowed' => ['minimal', 'detailed']],
                    'section_visibility' => [
                        'type' => 'boolean_map',
                        'allowed_keys' => ['hero_banner', 'store_info', 'categories', 'search', 'footer'],
                    ],
                ],
            ],
        ];
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->definitions());
    }

    public function get(string $key): array
    {
        $defs = $this->definitions();
        return $defs[$key] ?? $defs[self::FALLBACK_TEMPLATE_KEY];
    }

    /**
     * Resolve template metadata & version compatibility for a given OnlineStore.
     */
    public function resolveForStore(OnlineStore $store): array
    {
        $requestedKey = is_string($store->template_key) && trim($store->template_key) !== ''
            ? trim($store->template_key)
            : self::FALLBACK_TEMPLATE_KEY;

        $requestedVersion = is_string($store->template_version) && trim($store->template_version) !== ''
            ? trim($store->template_version)
            : null;

        $defs = $this->definitions();
        $isFallback = false;
        $fallbackReason = null;

        if (!isset($defs[$requestedKey])) {
            $resolvedKey = self::FALLBACK_TEMPLATE_KEY;
            $def = $defs[$resolvedKey];
            $resolvedVersion = $def['version'];
            $isFallback = true;
            $fallbackReason = 'template_not_found';
        } else {
            $resolvedKey = $requestedKey;
            $def = $defs[$resolvedKey];
            $supportedVersions = $def['supported_versions'] ?? [$def['version']];

            if ($requestedVersion !== null && in_array($requestedVersion, $supportedVersions, true)) {
                $resolvedVersion = $requestedVersion;
            } elseif ($requestedVersion === null) {
                $resolvedVersion = $def['version'];
            } else {
                // Version mismatch: fall back cleanly to the template's current supported version
                $resolvedVersion = $def['version'];
                $isFallback = true;
                $fallbackReason = 'incompatible_version';
            }
        }

        return [
            'requested_key' => $requestedKey,
            'resolved_key' => $resolvedKey,
            'requested_version' => $requestedVersion ?? $resolvedVersion,
            'resolved_version' => $resolvedVersion,
            'is_fallback' => $isFallback,
            'fallback_reason' => $fallbackReason,
            'metadata' => $def,
        ];
    }

    /**
     * Merge template defaults, store identity, and tenant customization with strict sanitization.
     */
    public function resolveCustomization(OnlineStore $store, array $templateMeta, ?string $fallbackLogoUrl = null): array
    {
        $defaults = $templateMeta['default_configuration'] ?? [];
        $schema = $templateMeta['customizable_fields'] ?? [];

        $seedFromStore = [];
        if (!empty($store->primary_color)) {
            $seedFromStore['primary_color'] = $store->primary_color;
        }
        if (!empty($fallbackLogoUrl ?? $store->logo_url)) {
            $seedFromStore['logo_url'] = $fallbackLogoUrl ?? $store->logo_url;
        }
        if (!empty($store->banner_url)) {
            $seedFromStore['banner_url'] = $store->banner_url;
        }

        $tenantCustom = is_array($store->template_customization) ? $store->template_customization : [];
        $mergedInput = array_merge($seedFromStore, $tenantCustom);

        return $this->sanitizeAgainstSchema($mergedInput, $defaults, $schema);
    }

    /**
     * Validate and normalize tenant customization payload against a template's customizable_fields.
     */
    public function validateCustomizationInput(string $templateKey, array $input): array
    {
        $meta = $this->get($templateKey);
        return $this->sanitizeAgainstSchema(
            $input,
            $meta['default_configuration'] ?? [],
            $meta['customizable_fields'] ?? []
        );
    }

    private function sanitizeAgainstSchema(array $input, array $defaults, array $schema): array
    {
        $result = $defaults;

        foreach ($schema as $field => $rules) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $rawVal = $input[$field];
            $type = $rules['type'] ?? 'string';

            if ($type === 'hex_color') {
                $sanitized = $this->sanitizeHexColor($rawVal);
                if ($sanitized !== null) {
                    $result[$field] = $sanitized;
                }
            } elseif ($type === 'image_url') {
                $sanitized = $this->sanitizeSafeUrl($rawVal);
                $result[$field] = $sanitized;
            } elseif ($type === 'enum') {
                $allowed = $rules['allowed'] ?? [];
                if (is_string($rawVal) && in_array($rawVal, $allowed, true)) {
                    $result[$field] = $rawVal;
                }
            } elseif ($type === 'boolean_map') {
                $allowedKeys = $rules['allowed_keys'] ?? [];
                $baseMap = is_array($defaults[$field] ?? null) ? $defaults[$field] : [];
                if (is_array($rawVal)) {
                    foreach ($allowedKeys as $k) {
                        if (array_key_exists($k, $rawVal)) {
                            $baseMap[$k] = (bool) $rawVal[$k];
                        }
                    }
                }
                $result[$field] = $baseMap;
            }
        }

        return $result;
    }

    private function sanitizeHexColor(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if (preg_match('/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/', $trimmed) === 1) {
            return strtoupper($trimmed);
        }
        return null;
    }

    private function sanitizeSafeUrl(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim(strip_tags($value));
        if ($trimmed === '') {
            return null;
        }
        // Allow safe relative storage paths or http/https URLs; reject javascript:, data:, vbscript:, etc.
        if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//')) {
            return Str::limit($trimmed, 500, '');
        }
        if (preg_match('#^https?://#i', $trimmed) === 1 && filter_var($trimmed, FILTER_VALIDATE_URL) !== false) {
            return Str::limit($trimmed, 500, '');
        }
        return null;
    }
}
