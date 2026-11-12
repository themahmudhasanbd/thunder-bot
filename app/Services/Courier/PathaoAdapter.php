<?php

namespace App\Services\Courier;

use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Pathao Courier merchant API adapter.
 *
 * Implements the official Pathao Courier Merchant API
 * (merchant.pathao.com → courier/developer-api):
 *
 * - POST /aladdin/api/v1/issue-token   — OAuth password grant (JSON body);
 *                                        also accepts grant_type=refresh_token
 * - POST /aladdin/api/v1/orders        — create a consignment
 * - POST /aladdin/api/v1/orders/bulk   — async bulk creation
 * - GET  /aladdin/api/v1/orders/{consignment_id}/info — order status
 * - POST /aladdin/api/v1/merchant/price-plan — delivery price estimate
 * - GET  /aladdin/api/v1/stores        — merchant stores
 * - GET  /aladdin/api/v1/city-list     — cities
 * - GET  /aladdin/api/v1/cities/{city_id}/zone-list — zones
 * - GET  /aladdin/api/v1/zones/{zone_id}/area-list  — areas
 *
 * Base URL: https://api-hermes.pathao.com
 * Sandbox:  https://courier-api-sandbox.pathao.com
 *
 * Tokens live 5 days (expires_in = 432000). The token is cached per
 * client_id and renewed via the refresh_token grant, per the official
 * guidance to persist the token instead of re-issuing on every call.
 */
class PathaoAdapter implements CourierAdapter
{
    public function __construct(
        protected string $baseUrl = 'https://api-hermes.pathao.com'
    ) {}

    public function name(): string { return 'pathao'; }
    public function label(): string { return 'Pathao'; }

    protected function baseUrl(array $config): string
    {
        $override = trim((string) ($config['settings']['base_url'] ?? ''));
        return $override !== '' ? rtrim($override, '/') : $this->baseUrl;
    }

    public function createShipment(Order $order, array $config): array
    {
        $creds = $config['credentials'];
        $settings = $config['settings'] ?? [];
        $storeId = $settings['store_id'] ?? null;

        if (!$storeId) {
            throw new CourierException('Pathao needs a store ID — set it in courier settings.');
        }

        $token = $this->accessToken($creds, $this->baseUrl($config));

        $payload = [
            'store_id' => (int) $storeId,
            'merchant_order_id' => (string) $order->order_number,
            'recipient_name' => $this->truncate((string) $order->customer_name, 100),
            // Official: 11 digits, starts with 01.
            'recipient_phone' => $this->normalizePhone((string) $order->customer_phone),
            // Official: 10–220 chars.
            'recipient_address' => $this->address((string) ($order->customer_address ?? '')),
            // 48 = normal, 12 = on demand.
            'delivery_type' => (int) ($settings['delivery_type'] ?? 48),
            // 1 = document, 2 = parcel.
            'item_type' => (int) ($settings['item_type'] ?? 2),
            'special_instruction' => $this->truncate(
                (string) ($settings['note'] ?? "Thunder Bot order {$order->order_number}"), 220
            ),
            'item_quantity' => $this->itemQuantity($order),
            // Official: 0.5–10 kg.
            'item_weight' => $this->weightKg($settings),
            'amount_to_collect' => (float) $order->total,
        ];

        // Official: city/zone/area are auto-detected from the address when
        // omitted — do NOT send null or a guessed default (it misroutes).
        foreach (['recipient_city', 'recipient_zone', 'recipient_area'] as $field) {
            if (!empty($settings[$field])) {
                $payload[$field] = (int) $settings[$field];
            }
        }

        $description = $this->itemDescription($order);
        if ($description !== '') {
            $payload['item_description'] = $this->truncate($description, 220);
        }

        $response = Http::timeout(25)->acceptJson()->withToken($token)
            ->post($this->baseUrl($config).'/aladdin/api/v1/orders', $payload);

        if (!$response->successful()) {
            throw new CourierException(
                'Pathao rejected the booking: '.$this->errorMessage($response, $response->status())
            );
        }

        $data = $response->json();
        $inner = $data['data'] ?? [];
        $trackingId = $inner['consignment_id'] ?? null;

        if (!$trackingId) {
            throw new CourierException('Pathao booking failed: '.$this->errorMessage($response));
        }

        return [
            'tracking_id' => (string) $trackingId,
            'status' => (string) ($inner['order_status'] ?? 'Pending'),
            'meta' => [
                'merchant_order_id' => $inner['merchant_order_id'] ?? $order->order_number,
                'delivery_fee' => $inner['delivery_fee'] ?? null,
            ],
        ];
    }

    public function trackShipment(string $trackingId, array $config): array
    {
        $token = $this->accessToken($config['credentials'], $this->baseUrl($config));

        $response = Http::timeout(20)->acceptJson()->withToken($token)
            ->get($this->baseUrl($config).'/aladdin/api/v1/orders/'.$trackingId.'/info');

        if (!$response->successful()) {
            throw new CourierException(
                'Pathao tracking lookup failed: '.$this->errorMessage($response, $response->status())
            );
        }

        $inner = $response->json('data', []);
        $status = $inner['order_status_slug'] ?? $inner['order_status'] ?? 'unknown';

        return ['status' => (string) $status, 'meta' => ['raw' => $response->json()]];
    }

    /**
     * The official Pathao merchant API exposes no order-cancellation
     * endpoint — cancellations happen in the merchant dashboard.
     */
    public function cancelShipment(string $trackingId, array $config, ?string $reason = null): array
    {
        throw new CourierException(
            'Pathao\'s merchant API does not support order cancellation — cancel it from the Pathao merchant dashboard.'
        );
    }

    /** Verify credentials: issue a token and list the merchant's stores. */
    public function testConnection(array $config): array
    {
        $token = $this->accessToken($config['credentials'], $this->baseUrl($config));

        $response = Http::timeout(20)->acceptJson()->withToken($token)
            ->get($this->baseUrl($config).'/aladdin/api/v1/stores');

        if (!$response->successful()) {
            throw new CourierException(
                'Pathao connection test failed: '.$this->errorMessage($response, $response->status())
            );
        }

        $stores = $response->json('data.data', []);
        $count = is_array($stores) ? count($stores) : 0;

        return [
            'ok' => true,
            'detail' => "Connected. {$count} store(s) found on the Pathao merchant account.",
            'meta' => ['store_count' => $count],
        ];
    }

    /**
     * Official OAuth flow. JSON body (Content-Type: application/json).
     * Tries the refresh_token grant first when a cached refresh token exists,
     * otherwise the password grant. Result is cached until near expiry.
     *
     * @throws CourierException
     */
    public function accessToken(array $creds, string $baseUrl): string
    {
        $cacheKey = 'pathao_token_'.md5((string) ($creds['client_id'] ?? ''));
        $cached = Cache::get($cacheKey);

        if (is_array($cached)
            && !empty($cached['access_token'])
            && ($cached['expires_at'] ?? 0) > time() + 300
        ) {
            return $cached['access_token'];
        }

        // Refresh grant (official) — no merchant password needed.
        if (!empty($cached['refresh_token'])) {
            $token = $this->issueToken($baseUrl, [
                'client_id' => $creds['client_id'] ?? '',
                'client_secret' => $creds['client_secret'] ?? '',
                'grant_type' => 'refresh_token',
                'refresh_token' => $cached['refresh_token'],
            ]);
            if ($token) {
                $this->cacheToken($cacheKey, $token);
                return $token['access_token'];
            }
        }

        // Password grant (official).
        $token = $this->issueToken($baseUrl, [
            'client_id' => $creds['client_id'] ?? '',
            'client_secret' => $creds['client_secret'] ?? '',
            'grant_type' => 'password',
            'username' => $creds['username'] ?? '',
            'password' => $creds['password'] ?? '',
        ]);

        if (!$token) {
            Cache::forget($cacheKey);
            throw new CourierException('Pathao authentication failed — check the API credentials.');
        }

        $this->cacheToken($cacheKey, $token);

        return $token['access_token'];
    }

    /** @return ?array{access_token: string, refresh_token?: string, expires_in?: int} */
    protected function issueToken(string $baseUrl, array $body): ?array
    {
        $response = Http::timeout(20)->acceptJson()
            ->post($baseUrl.'/aladdin/api/v1/issue-token', $body);

        $token = $response->json('access_token');

        return $token ? $response->json() : null;
    }

    protected function cacheToken(string $cacheKey, array $token): void
    {
        // Official expires_in is 432000s (5 days); renew a bit early.
        $ttl = max(600, (int) ($token['expires_in'] ?? 432000) - 600);
        $token['expires_at'] = time() + $ttl;
        Cache::put($cacheKey, $token, $ttl);
    }

    /**
     * Official delivery price estimate.
     * POST /aladdin/api/v1/merchant/price-plan
     *
     * @param  array{recipient_city?: int, recipient_zone?: int, item_weight?: float, delivery_type?: int, item_type?: int}  $params
     * @return array{final_price: float|null, raw: array}
     *
     * @throws CourierException
     */
    public function estimateCharge(array $config, array $params = []): array
    {
        $settings = $config['settings'] ?? [];
        $storeId = $settings['store_id'] ?? null;
        $city = $params['recipient_city'] ?? $settings['recipient_city'] ?? null;
        $zone = $params['recipient_zone'] ?? $settings['recipient_zone'] ?? null;

        if (!$storeId || !$city || !$zone) {
            throw new CourierException(
                'Pathao price estimates need a store ID plus recipient city and zone in courier settings.'
            );
        }

        $token = $this->accessToken($config['credentials'], $this->baseUrl($config));

        $response = Http::timeout(20)->acceptJson()->withToken($token)
            ->post($this->baseUrl($config).'/aladdin/api/v1/merchant/price-plan', [
                'store_id' => (int) $storeId,
                'item_type' => (int) ($params['item_type'] ?? $settings['item_type'] ?? 2),
                'delivery_type' => (int) ($params['delivery_type'] ?? $settings['delivery_type'] ?? 48),
                'item_weight' => $this->weightKg($settings, (float) ($params['item_weight'] ?? 0)),
                'recipient_city' => (int) $city,
                'recipient_zone' => (int) $zone,
            ]);

        if (!$response->successful()) {
            throw new CourierException(
                'Pathao price estimate failed: '.$this->errorMessage($response, $response->status())
            );
        }

        $data = $response->json('data', []);

        return [
            'final_price' => isset($data['final_price']) ? (float) $data['final_price'] : null,
            'raw' => $data,
        ];
    }

    /** Official: GET /aladdin/api/v1/stores */
    public function stores(array $config): array
    {
        return $this->authedGet($config, '/aladdin/api/v1/stores')['data']['data'] ?? [];
    }

    /** Official: GET /aladdin/api/v1/city-list */
    public function cities(array $config): array
    {
        return $this->authedGet($config, '/aladdin/api/v1/city-list')['data']['data'] ?? [];
    }

    /** Official: GET /aladdin/api/v1/cities/{city_id}/zone-list */
    public function zones(array $config, int $cityId): array
    {
        return $this->authedGet($config, "/aladdin/api/v1/cities/{$cityId}/zone-list")['data']['data'] ?? [];
    }

    /** Official: GET /aladdin/api/v1/zones/{zone_id}/area-list */
    public function areas(array $config, int $zoneId): array
    {
        return $this->authedGet($config, "/aladdin/api/v1/zones/{$zoneId}/area-list")['data']['data'] ?? [];
    }

    /** @throws CourierException */
    protected function authedGet(array $config, string $path): array
    {
        $token = $this->accessToken($config['credentials'], $this->baseUrl($config));

        $response = Http::timeout(20)->acceptJson()->withToken($token)
            ->get($this->baseUrl($config).$path);

        if (!$response->successful()) {
            throw new CourierException(
                'Pathao request failed: '.$this->errorMessage($response, $response->status())
            );
        }

        return $response->json();
    }

    /** Normalize to 11-digit 01XXXXXXXXX. */
    protected function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '880')) {
            $digits = '0'.substr($digits, 3);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = '0'.$digits;
        }

        return $digits !== '' ? $digits : $phone;
    }

    /** Official: recipient_address must be 10–220 chars. */
    protected function address(string $address): string
    {
        $address = trim($address);

        if ($address === '') {
            return 'Address not provided, Bangladesh';
        }

        if (mb_strlen($address) < 10) {
            $address = trim($address.', Bangladesh');
        }

        return mb_strlen($address) > 220 ? mb_substr($address, 0, 220) : $address;
    }

    protected function truncate(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    /** Official: item_weight must be 0.5–10 kg. */
    protected function weightKg(array $settings, float $override = 0): float
    {
        $weight = $override > 0 ? $override : (float) ($settings['default_weight_kg'] ?? 0.5);

        return min(10.0, max(0.5, $weight));
    }

    protected function itemQuantity(Order $order): int
    {
        $items = is_array($order->items) ? $order->items : [];
        $qty = 0;
        foreach ($items as $item) {
            $qty += (int) ($item['quantity'] ?? $item['qty'] ?? 1);
        }

        return max(1, $qty);
    }

    protected function itemDescription(Order $order): string
    {
        $items = is_array($order->items) ? $order->items : [];
        $names = [];
        foreach ($items as $item) {
            $name = (string) ($item['name'] ?? $item['title'] ?? '');
            if ($name !== '') {
                $names[] = $name.' x'.(int) ($item['quantity'] ?? $item['qty'] ?? 1);
            }
        }

        return $names ? implode(', ', $names) : '';
    }

    /** Extract the most useful message from Pathao's error shapes. */
    protected function errorMessage($response, ?int $httpStatus = null): string
    {
        $data = $response->json();

        if (is_array($data)) {
            if (!empty($data['message'])) {
                $msg = (string) $data['message'];
                if (!empty($data['errors']) && is_array($data['errors'])) {
                    $details = [];
                    foreach ($data['errors'] as $field => $messages) {
                        $details[] = $field.': '.implode(', ', (array) $messages);
                    }
                    if ($details) {
                        $msg .= ' ('.implode('; ', $details).')';
                    }
                }
                return $msg;
            }
            if (!empty($data['error'])) {
                return (string) $data['error'];
            }
        }

        return $httpStatus ? 'HTTP '.$httpStatus : 'unknown error';
    }
}
