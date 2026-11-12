<?php

namespace App\Services\Courier;

use App\Models\Order;
use Illuminate\Support\Facades\Http;

/**
 * RedX (api.redx.com.bd) adapter.
 *
 * Implements the official RedX Open API (v1):
 *
 * - POST /parcel                       — create a parcel
 * - GET  /parcel/info/{tracking_id}     — parcel details
 * - GET  /parcel/track/{tracking_id}   — tracking timeline
 * - PUT  /parcels                       — update a parcel (incl. cancel)
 * - GET  /areas                         — delivery area list
 * - POST /pickup/store                  — create a pickup store
 * - GET  /pickup/stores                 — pickup store list
 * - GET  /pickup/store/info/{id}        — pickup store details
 * - POST /charge/charge_calculator      — delivery charge estimate
 *
 * Auth: `API-ACCESS-TOKEN: Bearer <redacted> header.
 * Sandbox: https://sandbox.redx.com.bd
 */
class RedxAdapter implements CourierAdapter
{
    public function __construct(
        protected string $baseUrl = 'https://api.redx.com.bd/v1'
    ) {}

    public function name(): string { return 'redx'; }
    public function label(): string { return 'RedX'; }

    protected function baseUrl(array $config): string
    {
        $override = trim((string) ($config['settings']['base_url'] ?? ''));
        return $override !== '' ? rtrim($override, '/') : $this->baseUrl;
    }

    protected function headers(array $creds): array
    {
        return [
            // Official: the header value includes the Bearer scheme.
            'API-ACCESS-TOKEN' => 'Bearer '.($creds['api_token'] ?? ''),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    public function createShipment(Order $order, array $config): array
    {
        $creds = $config['credentials'];
        $settings = $config['settings'] ?? [];

        $pickupStoreId = $settings['pickup_store_id'] ?? null;
        $areaId = $settings['delivery_area_id'] ?? null;
        if (!$pickupStoreId || !$areaId) {
            throw new CourierException(
                'RedX needs a pickup store and a delivery area — set them in courier settings.'
            );
        }

        $response = Http::timeout(25)->withHeaders($this->headers($creds))
            ->post($this->baseUrl($config).'/parcel', [
                'customer_name' => (string) $order->customer_name,
                'customer_phone' => $this->normalizePhone((string) $order->customer_phone),
                'delivery_area' => (string) ($settings['delivery_area'] ?? ''),
                'delivery_area_id' => $areaId,
                'customer_address' => (string) ($order->customer_address ?? 'N/A'),
                'merchant_invoice_id' => (string) $order->order_number,
                'cash_collection_amount' => (string) (float) $order->total,
                // Official: parcel weight in grams.
                'parcel_weight' => (string) max(1, (int) ($settings['default_weight_grams'] ?? 500)),
                'instruction' => (string) ($settings['note'] ?? "Thunder Bot order {$order->order_number}"),
                // Official: compensation / declared value.
                'value' => (string) (float) ($settings['parcel_value'] ?? $order->total),
                'is_closed_box' => filter_var($settings['is_closed_box'] ?? false, FILTER_VALIDATE_BOOL),
                'pickup_store_id' => $pickupStoreId,
                'parcel_details_json' => $this->parcelDetails($order),
            ]);

        if (!$response->successful()) {
            throw new CourierException(
                'RedX rejected the booking: '.$this->errorMessage($response, $response->status())
            );
        }

        $data = $response->json();
        $trackingId = $data['tracking_id']
            ?? $data['tracking_code']
            ?? $data['data']['tracking_id']
            ?? null;

        if (!$trackingId) {
            throw new CourierException('RedX booking failed: '.$this->errorMessage($response));
        }

        return [
            'tracking_id' => (string) $trackingId,
            'status' => (string) ($data['status'] ?? 'created'),
            'meta' => ['raw' => $data],
        ];
    }

    public function trackShipment(string $trackingId, array $config): array
    {
        $response = Http::timeout(20)->withHeaders($this->headers($config['credentials']))
            ->get($this->baseUrl($config).'/parcel/track/'.$trackingId);

        if (!$response->successful()) {
            throw new CourierException(
                'RedX tracking lookup failed: '.$this->errorMessage($response, $response->status())
            );
        }

        $data = $response->json();
        // Official tracking shape: {"tracking": [{"status": ..., "message_en": ...}, ...]}
        $status = $data['tracking'][0]['status'] ?? $data['status'] ?? 'unknown';

        return ['status' => (string) $status, 'meta' => $data];
    }

    /**
     * Official parcel update (incl. cancellation):
     * PUT /parcels {entity_type: "parcel-tracking-id", entity_id, update_details: {...}}
     */
    public function cancelShipment(string $trackingId, array $config, ?string $reason = null): array
    {
        $response = Http::timeout(25)->withHeaders($this->headers($config['credentials']))
            ->put($this->baseUrl($config).'/parcels', [
                'entity_type' => 'parcel-tracking-id',
                'entity_id' => $trackingId,
                'update_details' => [
                    'property_name' => 'status',
                    'new_value' => 'cancelled',
                    'reason' => $reason ?? 'Cancelled by merchant',
                ],
            ]);

        if (!$response->successful()) {
            throw new CourierException(
                'RedX parcel cancellation failed: '.$this->errorMessage($response, $response->status())
            );
        }

        return ['status' => 'cancel_requested', 'meta' => ['raw' => $response->json()]];
    }

    /** Verify credentials: the account's pickup stores must be listable. */
    public function testConnection(array $config): array
    {
        $stores = $this->pickupStores($config);
        $count = is_array($stores) ? count($stores) : 0;

        return [
            'ok' => true,
            'detail' => "Connected. {$count} pickup store(s) found on the RedX account.",
            'meta' => ['store_count' => $count],
        ];
    }

    /** Official: GET /areas */
    public function areas(array $config): array
    {
        return $this->authedGet($config, '/areas');
    }

    /** Official: GET /pickup/stores */
    public function pickupStores(array $config): array
    {
        $data = $this->authedGet($config, '/pickup/stores');

        return $data['stores'] ?? $data['data'] ?? $data;
    }

    /** Official: GET /parcel/info/{tracking_id} */
    public function parcelInfo(array $config, string $trackingId): array
    {
        return $this->authedGet($config, '/parcel/info/'.$trackingId);
    }

    /** Official: GET /pickup/store/info/{pickup_store_id} */
    public function pickupStoreInfo(array $config, int|string $storeId): array
    {
        $data = $this->authedGet($config, '/pickup/store/info/'.$storeId);

        return $data['store'] ?? $data['data'] ?? $data;
    }

    /**
     * Official: POST /charge/charge_calculator
     * {delivery_area_id, pickup_area_id, cash_collection_amount, weight}
     */
    public function estimateCharge(array $config, array $params = []): array
    {
        $settings = $config['settings'] ?? [];
        $areaId = $params['delivery_area_id'] ?? $settings['delivery_area_id'] ?? null;
        $pickupAreaId = $params['pickup_area_id'] ?? $settings['pickup_area_id'] ?? null;
        $amount = (float) ($params['cash_collection_amount'] ?? 0);

        // Best effort: derive the pickup area from the pickup store itself.
        if (!$pickupAreaId && !empty($settings['pickup_store_id'])) {
            try {
                $store = $this->pickupStoreInfo($config, $settings['pickup_store_id']);
                $pickupAreaId = $store['area_id'] ?? $store['areaId'] ?? null;
            } catch (\Throwable) {
                $pickupAreaId = null;
            }
        }

        if (!$areaId || !$pickupAreaId) {
            throw new CourierException(
                'RedX charge estimates need a delivery area ID and a pickup area ID in courier settings.'
            );
        }

        $response = Http::timeout(20)->withHeaders($this->headers($config['credentials']))
            ->post($this->baseUrl($config).'/charge/charge_calculator', [
                'delivery_area_id' => $areaId,
                'pickup_area_id' => $pickupAreaId,
                'cash_collection_amount' => $amount,
                // Official charge calculator takes weight in grams.
                'weight' => (int) ($params['weight_grams'] ?? $settings['default_weight_grams'] ?? 500),
            ]);

        if (!$response->successful()) {
            throw new CourierException(
                'RedX charge estimate failed: '.$this->errorMessage($response, $response->status())
            );
        }

        $data = $response->json();

        return [
            'final_price' => isset($data['delivery_charge'])
                ? (float) $data['delivery_charge']
                : (isset($data['total_charge']) ? (float) $data['total_charge'] : null),
            'raw' => $data,
        ];
    }

    /** @throws CourierException */
    protected function authedGet(array $config, string $path): array
    {
        $response = Http::timeout(20)->withHeaders($this->headers($config['credentials']))
            ->get($this->baseUrl($config).$path);

        if (!$response->successful()) {
            throw new CourierException(
                'RedX request failed: '.$this->errorMessage($response, $response->status())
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

    protected function parcelDetails(Order $order): array
    {
        $items = is_array($order->items) ? $order->items : [];
        $details = [];
        foreach ($items as $item) {
            $details[] = [
                'name' => (string) ($item['name'] ?? $item['title'] ?? 'Item'),
                'category' => 'General',
                'value' => (string) (float) ($item['price'] ?? 0),
            ];
        }

        return $details ?: [[
            'name' => 'Order '.$order->order_number,
            'category' => 'General',
            'value' => (string) (float) $order->total,
        ]];
    }

    /** Extract the most useful message from RedX's error shapes. */
    protected function errorMessage($response, ?int $httpStatus = null): string
    {
        $data = $response->json();

        if (is_array($data)) {
            if (!empty($data['validation_errors']) && is_array($data['validation_errors'])) {
                $details = [];
                foreach ($data['validation_errors'] as $field => $messages) {
                    $details[] = $field.': '.implode(', ', (array) $messages);
                }
                return implode('; ', $details);
            }
            if (!empty($data['message'])) {
                return (string) $data['message'];
            }
            if (!empty($data['error'])) {
                return (string) $data['error'];
            }
        }

        return $httpStatus ? 'HTTP '.$httpStatus : 'unknown error';
    }
}
