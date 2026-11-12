<?php

namespace App\Services\Courier;

use App\Models\Order;

/**
 * Unified courier adapter contract.
 *
 * Each adapter talks to one Bangladeshi courier's API and normalizes the
 * result. Credentials come from the workspace's CourierConfig (decrypted).
 */
interface CourierAdapter
{
    /** Machine name: steadfast|redx|pathao */
    public function name(): string;

    /** Human label for the dashboard. */
    public function label(): string;

    /**
     * Book a shipment for the order.
     *
     * @param  array{credentials: array, settings: array}  $config
     * @return array{tracking_id: string, status: string, meta: array}
     *
     * @throws CourierException on any API/validation failure
     */
    public function createShipment(Order $order, array $config): array;

    /**
     * Fetch the live tracking status.
     *
     * @return array{status: string, meta: array}
     *
     * @throws CourierException
     */
    public function trackShipment(string $trackingId, array $config): array;

    /**
     * Cancel (or request cancellation of) a booked shipment.
     *
     * @return array{status: string, meta: array}
     *
     * @throws CourierException when the provider does not support cancellation
     */
    public function cancelShipment(string $trackingId, array $config, ?string $reason = null): array;

    /**
     * Verify the credentials against the live API without booking anything.
     *
     * @return array{ok: bool, detail: string, meta?: array}
     *
     * @throws CourierException on auth/network failure
     */
    public function testConnection(array $config): array;
}
