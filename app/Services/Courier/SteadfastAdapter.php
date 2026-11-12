<?php

namespace App\Services\Courier;

use App\Models\Order;
use Illuminate\Support\Facades\Http;

/**
 * Steadfast (portal.steadfast.com.bd) adapter.
 *
 * Implements the official Steadfast Courier API V1:
 * https://portal.steadfast.com.bd/api/v1
 * (also reachable via https://portal.packzy.com/api/v1)
 *
 * Auth: `Api-Key` + `Secret-Key` request headers on every call.
 *
 * - POST /create_order                 — single consignment
 * - POST /create_order/bulk-order      — bulk ({"data": [...]} up to 500)
 * - GET  /status_by_cid/{id}          — status by consignment id
 * - GET  /status_by_invoice/{invoice}  — status by invoice
 * - GET  /status_by_trackingcode/{code}— status by tracking code
 * - POST /return-request/store        — cancel / return request
 * - GET  /get_balance                 — merchant COD balance
 * - GET  /fraud_check/{phone}         — customer delivery history / risk
 *
 * Status endpoints return {"status":200,"delivery_status":"..."}.
 * Known delivery_status values: in_review, pending, picked, in_transit,
 * hold, delivered, partial_delivered, cancelled (+ *_approval_pending),
 * unknown.
 */
class SteadfastAdapter implements CourierAdapter
{
    public function __construct(
        protected string $baseUrl = 'https://portal.steadfast.com.bd/api/v1'
    ) {}

    public function name(): string { return 'steadfast'; }
    public function label(): string { return 'Steadfast'; }

    protected function baseUrl(array $config): string
    {
        $override = trim((string) ($config['settings']['base_url'] ?? ''));
        return $override !== '' ? rtrim($override, '/') : $this->baseUrl;
    }

    protected function headers(array $creds): array
    {
        return [
            'Api-Key' => $creds['api_key'] ?? '',
            'Secret-Key' => $creds['secret_key'] ?? '',
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    public function createShipment(Order $order, array $config): array
    {
        $settings = $config['settings'] ?? [];

        $payload = [
            'invoice' => (string) $order->order_number,
            // Official limits: name ≤ 100, address ≤ 250, note ≤ 480 chars.
            'recipient_name' => $this->truncate((string) $order->customer_name, 100),
            // Official: 11-digit phone number.
            'recipient_phone' => $this->normalizePhone((string) $order->customer_phone),
            'recipient_address' => $this->truncate((string) ($order->customer_address ?: 'N/A'), 250),
            'cod_amount' => (float) $order->total,
            'note' => $this->truncate(
                (string) ($settings['note'] ?? "Thunder Bot order {$order->order_number}"), 480
            ),
            'item_description' => $this->truncate(
                (string) ($settings['item_description'] ?? $this->itemDescription($order)), 200
            ),
        ];

        // Official optional fields.
        if (isset($settings['delivery_type']) && $settings['delivery_type'] !== '') {
            // 0 = home delivery (default), 1 = point delivery.
            $payload['delivery_type'] = (int) $settings['delivery_type'];
        }
        if (!empty($settings['alternative_phone'])) {
            $payload['alternative_phone'] = $this->normalizePhone((string) $settings['alternative_phone']);
        }
        if (!empty($settings['recipient_email'])) {
            $payload['recipient_email'] = (string) $settings['recipient_email'];
        }
        if (!empty($settings['total_lot'])) {
            $payload['total_lot'] = max(1, (int) $settings['total_lot']);
        }

        $response = Http::timeout(25)->withHeaders($this->headers($config['credentials']))
            ->post($this->baseUrl($config).'/create_order', $payload);

        if (!$response->successful()) {
            throw new CourierException(
                'Steadfast rejected the booking: '.$this->errorMessage($response, $response->status())
            );
        }

        $data = $response->json();
        $consignment = $data['consignment'] ?? null;

        if (($data['status'] ?? 0) !== 200 || !$consignment || empty($consignment['tracking_code'])) {
            throw new CourierException('Steadfast booking failed: '.$this->errorMessage($response));
        }

        return [
            'tracking_id' => (string) $consignment['tracking_code'],
            'status' => (string) ($consignment['status'] ?? 'in_review'),
            'meta' => [
                'consignment_id' => $consignment['consignment_id'] ?? null,
                'invoice' => $consignment['invoice'] ?? $order->order_number,
            ],
        ];
    }

    /**
     * Bulk consignment creation.
     * Official: POST /create_order/bulk-order with {"data": [...]} (max 500).
     * Response: {"status":200,"message":"...","data":[{"invoice":..,"consignment_id":..,"tracking_code":..,"status":"success"|"error"}]}
     *
     * @param  Order[]  $orders
     * @return array<int, array{invoice: string, tracking_id: ?string, status: string}>
     *
     * @throws CourierException
     */
    public function createBulkShipments(array $orders, array $config): array
    {
        $settings = $config['settings'] ?? [];

        $items = [];
        foreach ($orders as $order) {
            $items[] = [
                'invoice' => (string) $order->order_number,
                'recipient_name' => $this->truncate((string) $order->customer_name, 100),
                'recipient_phone' => $this->normalizePhone((string) $order->customer_phone),
                'recipient_address' => $this->truncate((string) ($order->customer_address ?: 'N/A'), 250),
                'cod_amount' => (float) $order->total,
                'note' => $this->truncate(
                    (string) ($settings['note'] ?? "Thunder Bot order {$order->order_number}"), 480
                ),
            ];
        }

        $response = Http::timeout(60)->withHeaders($this->headers($config['credentials']))
            ->post($this->baseUrl($config).'/create_order/bulk-order', ['data' => $items]);

        if (!$response->successful()) {
            throw new CourierException(
                'Steadfast rejected the bulk booking: '.$this->errorMessage($response, $response->status())
            );
        }

        $results = [];
        foreach ($response->json('data', []) as $row) {
            $results[] = [
                'invoice' => (string) ($row['invoice'] ?? ''),
                'tracking_id' => isset($row['tracking_code']) ? (string) $row['tracking_code'] : null,
                'status' => (string) ($row['status'] ?? 'error'),
            ];
        }

        return $results;
    }

    public function trackShipment(string $trackingId, array $config): array
    {
        $response = Http::timeout(20)->withHeaders($this->headers($config['credentials']))
            ->get($this->baseUrl($config).'/status_by_trackingcode/'.$trackingId);

        if (!$response->successful()) {
            throw new CourierException(
                'Steadfast tracking lookup failed: '.$this->errorMessage($response, $response->status())
            );
        }

        $status = $response->json('delivery_status', 'unknown');

        return ['status' => (string) $status, 'meta' => ['raw' => $response->json()]];
    }

    /**
     * Official: Steadfast has no direct cancel endpoint — cancellations go
     * through the return-request API.
     * POST /return-request/store {identifier, identifier_type, reason}
     */
    public function cancelShipment(string $trackingId, array $config, ?string $reason = null): array
    {
        $response = Http::timeout(25)->withHeaders($this->headers($config['credentials']))
            ->post($this->baseUrl($config).'/return-request/store', [
                'identifier' => $trackingId,
                'identifier_type' => 'tracking_code',
                'reason' => $reason ?? 'Cancelled by merchant',
            ]);

        if (!$response->successful()) {
            throw new CourierException(
                'Steadfast return/cancel request failed: '.$this->errorMessage($response, $response->status())
            );
        }

        return ['status' => 'cancel_requested', 'meta' => ['raw' => $response->json()]];
    }

    /** Official: GET /get_balance → {"status":200,"current_balance":...} */
    public function testConnection(array $config): array
    {
        $response = Http::timeout(20)->withHeaders($this->headers($config['credentials']))
            ->get($this->baseUrl($config).'/get_balance');

        if (!$response->successful() || (int) $response->json('status', 0) !== 200) {
            throw new CourierException(
                'Steadfast connection test failed: '.$this->errorMessage($response, $response->status())
            );
        }

        $balance = (float) $response->json('current_balance', 0);

        return [
            'ok' => true,
            'detail' => 'Connected. Current balance: ৳'.number_format($balance, 2),
            'meta' => ['current_balance' => $balance],
        ];
    }

    /**
     * Official fraud check: customer delivery history for a phone number.
     * GET /fraud_check/{phone}
     *
     * @return array{total_parcels: int, total_delivered: int, total_cancelled: int, total_fraud_reports: int}
     *
     * @throws CourierException
     */
    public function fraudCheck(string $phone, array $config): array
    {
        $response = Http::timeout(20)->withHeaders($this->headers($config['credentials']))
            ->get($this->baseUrl($config).'/fraud_check/'.$this->normalizePhone($phone));

        if (!$response->successful()) {
            throw new CourierException(
                'Steadfast fraud check failed: '.$this->errorMessage($response, $response->status())
            );
        }

        return $response->json();
    }

    /** Normalize to the 11-digit 01XXXXXXXXX format Steadfast requires. */
    protected function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '880')) {
            $digits = '0'.substr($digits, 3);
        } elseif (str_starts_with($digits, '88') && strlen($digits) === 13) {
            $digits = '0'.substr($digits, 2);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = '0'.$digits;
        }

        return $digits !== '' ? $digits : $phone;
    }

    protected function truncate(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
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

        return $names ? implode(', ', $names) : 'Order '.$order->order_number;
    }

    /** Extract the most useful message from Steadfast's error shapes. */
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
