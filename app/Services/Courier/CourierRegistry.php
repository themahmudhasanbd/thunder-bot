<?php

namespace App\Services\Courier;

/**
 * Resolves a courier adapter by provider name.
 */
class CourierRegistry
{
    /**
     * @return array<string, class-string<CourierAdapter>>
     */
    public static function adapters(): array
    {
        return [
            'steadfast' => SteadfastAdapter::class,
            'redx' => RedxAdapter::class,
            'pathao' => PathaoAdapter::class,
        ];
    }

    public static function make(string $provider): CourierAdapter
    {
        $map = self::adapters();
        if (!isset($map[$provider])) {
            throw new CourierException("Unknown courier provider: {$provider}");
        }

        return app($map[$provider]);
    }

    /**
     * Provider metadata for the dashboard settings UI.
     *
     * Field shape: {key, label, type: text|number|password, hint?}.
     * `hint` is shown under the input to guide the client.
     */
    public static function catalog(): array
    {
        return [
            [
                'name' => 'steadfast',
                'label' => 'Steadfast',
                'credential_fields' => [
                    ['key' => 'api_key', 'label' => 'API Key', 'type' => 'password'],
                    ['key' => 'secret_key', 'label' => 'Secret Key', 'type' => 'password'],
                ],
                'setting_fields' => [
                    ['key' => 'note', 'label' => 'Default note', 'type' => 'text',
                        'hint' => 'Delivery instruction printed on the consignment (max 480 chars).'],
                    ['key' => 'delivery_type', 'label' => 'Delivery type', 'type' => 'text',
                        'hint' => '0 = home delivery (default), 1 = point delivery. Leave empty for home.'],
                    ['key' => 'total_lot', 'label' => 'Default lot count', 'type' => 'number',
                        'hint' => 'Total piece count per parcel. Leave empty to omit.'],
                    ['key' => 'alternative_phone', 'label' => 'Alternative phone', 'type' => 'text',
                        'hint' => 'Secondary 11-digit contact number (optional).'],
                    ['key' => 'item_description', 'label' => 'Item description', 'type' => 'text',
                        'hint' => 'Parcel contents. Leave empty to auto-fill from the order items.'],
                    ['key' => 'base_url', 'label' => 'API base URL (advanced)', 'type' => 'text',
                        'hint' => 'Leave empty for https://portal.steadfast.com.bd/api/v1'],
                ],
            ],
            [
                'name' => 'redx',
                'label' => 'RedX',
                'credential_fields' => [
                    ['key' => 'api_token', 'label' => 'API Access Token', 'type' => 'password',
                        'hint' => 'From your RedX merchant account (API settings).'],
                ],
                'setting_fields' => [
                    ['key' => 'pickup_store_id', 'label' => 'Pickup store ID', 'type' => 'text',
                        'hint' => 'Use the "Load stores" button below to pick yours.'],
                    ['key' => 'delivery_area', 'label' => 'Default delivery area name', 'type' => 'text'],
                    ['key' => 'delivery_area_id', 'label' => 'Default delivery area ID', 'type' => 'text',
                        'hint' => 'Use the "Load areas" button below to pick the customer\'s area.'],
                    ['key' => 'default_weight_grams', 'label' => 'Default weight (grams)', 'type' => 'number',
                        'hint' => 'RedX takes parcel weight in grams.'],
                    ['key' => 'parcel_value', 'label' => 'Declared parcel value (৳)', 'type' => 'number',
                        'hint' => 'Compensation amount. Leave empty to use the order total.'],
                    ['key' => 'is_closed_box', 'label' => 'Closed box (true/false)', 'type' => 'text',
                        'hint' => 'Set "true" if the parcel ships in a sealed box.'],
                    ['key' => 'note', 'label' => 'Default instruction', 'type' => 'text'],
                    ['key' => 'base_url', 'label' => 'API base URL (advanced)', 'type' => 'text',
                        'hint' => 'Leave empty for https://api.redx.com.bd/v1 (sandbox: https://sandbox.redx.com.bd/v1)'],
                ],
            ],
            [
                'name' => 'pathao',
                'label' => 'Pathao',
                'credential_fields' => [
                    ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text',
                        'hint' => 'From merchant.pathao.com → API Credentials.'],
                    ['key' => 'client_secret', 'label' => 'Client Secret', 'type' => 'password'],
                    ['key' => 'username', 'label' => 'Merchant username', 'type' => 'text',
                        'hint' => 'Your Pathao merchant login email.'],
                    ['key' => 'password', 'label' => 'Merchant password', 'type' => 'password'],
                ],
                'setting_fields' => [
                    ['key' => 'store_id', 'label' => 'Store ID', 'type' => 'text',
                        'hint' => 'Your Pathao store (sets the pickup location). Use "Load stores" below.'],
                    ['key' => 'recipient_city', 'label' => 'Recipient city ID (optional)', 'type' => 'text',
                        'hint' => 'Leave empty — Pathao auto-detects the city from the address.'],
                    ['key' => 'recipient_zone', 'label' => 'Recipient zone ID (optional)', 'type' => 'text',
                        'hint' => 'Leave empty — Pathao auto-detects the zone from the address.'],
                    ['key' => 'recipient_area', 'label' => 'Recipient area ID (optional)', 'type' => 'text',
                        'hint' => 'Leave empty — Pathao auto-detects the area from the address.'],
                    ['key' => 'delivery_type', 'label' => 'Delivery type', 'type' => 'text',
                        'hint' => '48 = normal (default), 12 = on demand.'],
                    ['key' => 'item_type', 'label' => 'Item type', 'type' => 'text',
                        'hint' => '1 = document, 2 = parcel (default).'],
                    ['key' => 'default_weight_kg', 'label' => 'Default weight (kg)', 'type' => 'number',
                        'hint' => 'Pathao accepts 0.5–10 kg.'],
                    ['key' => 'note', 'label' => 'Default instruction', 'type' => 'text'],
                    ['key' => 'base_url', 'label' => 'API base URL (advanced)', 'type' => 'text',
                        'hint' => 'Leave empty for https://api-hermes.pathao.com (sandbox: https://courier-api-sandbox.pathao.com)'],
                ],
            ],
        ];
    }
}
