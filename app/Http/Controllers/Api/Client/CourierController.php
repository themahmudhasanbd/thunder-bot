<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\CourierConfig;
use App\Models\Order;
use App\Services\Courier\CourierException;
use App\Services\Courier\CourierRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Client API: courier configuration + booking shipments on orders.
 */
class CourierController extends Controller
{
    use PaginatesIndex;

    /** Provider catalog (credential/setting field metadata for the UI). */
    public function catalog()
    {
        return response()->json(['providers' => CourierRegistry::catalog()]);
    }

    public function index(Request $request)
    {
        $configs = CourierConfig::where('workspace_id', $request->user()->workspace_id)
            ->paginate($this->perPage($request, 25));

        return response()->json([
            'configs' => $configs->getCollection()->map(fn (CourierConfig $c) => [
                'id' => $c->id,
                'provider' => $c->provider,
                'is_active' => $c->is_active,
                'is_default' => $c->is_default,
                'settings' => $c->settings ?? [],
                'has_credentials' => !empty($c->decryptedCredentials()),
                'updated_at' => $c->updated_at,
            ])->values(),
            'meta' => [
                'current_page' => $configs->currentPage(),
                'last_page' => $configs->lastPage(),
                'per_page' => $configs->perPage(),
                'total' => $configs->total(),
            ],
        ]);
    }

    /**
     * Save (create or update) a provider's credentials + settings.
     * Credentials are stored encrypted and never returned.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(['steadfast', 'redx', 'pathao'])],
            'credentials' => 'sometimes|array',
            'settings' => 'sometimes|array',
            'is_active' => 'sometimes|boolean',
            'is_default' => 'sometimes|boolean',
        ]);

        $workspaceId = $request->user()->workspace_id;

        $config = CourierConfig::firstOrNew([
            'workspace_id' => $workspaceId,
            'provider' => $data['provider'],
        ]);

        // Only replace credentials when new ones are supplied; a
        // settings-only update (or set-default) must not wipe them.
        if (!empty($data['credentials'])) {
            $config->credentials = $data['credentials'];
        } elseif (!$config->exists) {
            return response()->json([
                'message' => 'Credentials are required when connecting a courier.',
            ], 422);
        }

        $config->settings = $data['settings'] ?? $config->settings ?? [];
        $config->is_active = $data['is_active'] ?? $config->is_active ?? true;
        $config->save();

        if (!empty($data['is_default'])) {
            CourierConfig::where('workspace_id', $workspaceId)
                ->where('id', '!=', $config->id)
                ->update(['is_default' => false]);
            $config->update(['is_default' => true]);
        }

        return response()->json([
            'config' => [
                'id' => $config->id,
                'provider' => $config->provider,
                'is_active' => $config->is_active,
                'is_default' => $config->is_default,
                'settings' => $config->settings ?? [],
                'has_credentials' => true,
            ],
        ], $config->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $id)
    {
        $config = CourierConfig::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $id)->firstOrFail();
        $config->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Book a courier shipment for an order.
     */
    public function ship(Request $request, string $orderId)
    {
        $order = Order::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $orderId)->firstOrFail();

        if ($order->courier_tracking_id) {
            return response()->json([
                'message' => 'This order is already booked with a courier.',
                'tracking_id' => $order->courier_tracking_id,
            ], 422);
        }

        $data = $request->validate([
            'provider' => ['sometimes', Rule::in(['steadfast', 'redx', 'pathao'])],
        ]);

        $config = $this->resolveConfig($request->user()->workspace_id, $data['provider'] ?? null);
        if (!$config) {
            return response()->json([
                'message' => 'No active courier configured. Add one in Settings → Couriers first.',
            ], 422);
        }

        try {
            $adapter = CourierRegistry::make($config->provider);
            $result = $adapter->createShipment($order, [
                'credentials' => $config->decryptedCredentials(),
                'settings' => $config->settings ?? [],
            ]);
        } catch (CourierException $e) {
            Log::warning('thunderbot.courier.ship_failed', [
                'order_id' => $order->id,
                'provider' => $config->provider,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $order->update([
            'courier_provider' => $config->provider,
            'courier_tracking_id' => $result['tracking_id'],
            'courier_status' => $result['status'],
            'courier_booked_at' => now(),
            'courier_meta' => $result['meta'] ?? [],
            'status' => $order->status === 'pending' ? 'confirmed' : $order->status,
        ]);

        return response()->json([
            'order_id' => $order->id,
            'provider' => $config->provider,
            'tracking_id' => $result['tracking_id'],
            'courier_status' => $result['status'],
        ]);
    }

    /**
     * Refresh the live tracking status for a shipped order.
     */
    public function tracking(Request $request, string $orderId)
    {
        $order = Order::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $orderId)->firstOrFail();

        if (!$order->courier_tracking_id || !$order->courier_provider) {
            return response()->json(['message' => 'This order has no courier booking yet.'], 422);
        }

        $config = CourierConfig::where('workspace_id', $request->user()->workspace_id)
            ->where('provider', $order->courier_provider)
            ->first();

        if (!$config) {
            return response()->json([
                'courier_status' => $order->courier_status,
                'tracking_id' => $order->courier_tracking_id,
                'note' => 'Courier config removed; showing last known status.',
            ]);
        }

        try {
            $adapter = CourierRegistry::make($config->provider);
            $result = $adapter->trackShipment($order->courier_tracking_id, [
                'credentials' => $config->decryptedCredentials(),
                'settings' => $config->settings ?? [],
            ]);
            $order->update(['courier_status' => $result['status']]);
        } catch (CourierException $e) {
            return response()->json([
                'courier_status' => $order->courier_status,
                'tracking_id' => $order->courier_tracking_id,
                'note' => 'Live lookup failed; showing last known status.',
            ]);
        }

        return response()->json([
            'tracking_id' => $order->courier_tracking_id,
            'courier_status' => $order->courier_status,
        ]);
    }

    /**
     * Test the provider credentials against the live API (no booking made).
     */
    public function test(Request $request)
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(['steadfast', 'redx', 'pathao'])],
        ]);

        $config = CourierConfig::where('workspace_id', $request->user()->workspace_id)
            ->where('provider', $data['provider'])
            ->first();

        if (!$config || empty($config->decryptedCredentials())) {
            return response()->json(['ok' => false, 'message' => 'Save credentials for this provider first.'], 422);
        }

        try {
            $adapter = CourierRegistry::make($config->provider);
            $result = $adapter->testConnection($this->adapterConfig($config));
        } catch (CourierException $e) {
            Log::warning('thunderbot.courier.test_failed', [
                'provider' => $config->provider,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 502);
        }

        return response()->json(['ok' => true, 'detail' => $result['detail'] ?? 'Connected.']);
    }

    /**
     * Provider lookups for settings pickers.
     * GET /api/client/couriers/{provider}/lookup?type=areas|pickup_stores|stores|cities|zones&parent_id=
     *
     * - redx:   areas, pickup_stores
     * - pathao: stores, cities, zones (parent_id = city_id)
     */
    public function lookup(Request $request, string $provider)
    {
        if (!in_array($provider, ['steadfast', 'redx', 'pathao'], true)) {
            return response()->json(['message' => 'Unknown provider.'], 404);
        }

        $data = $request->validate([
            'type' => ['required', Rule::in(['areas', 'pickup_stores', 'stores', 'cities', 'zones'])],
            'parent_id' => 'sometimes|integer',
        ]);

        $config = CourierConfig::where('workspace_id', $request->user()->workspace_id)
            ->where('provider', $provider)
            ->first();

        if (!$config || empty($config->decryptedCredentials())) {
            return response()->json(['message' => 'Save credentials for this provider first.'], 422);
        }

        try {
            $adapter = CourierRegistry::make($provider);
            $cfg = $this->adapterConfig($config);

            $items = match ($provider.'.'.$data['type']) {
                'redx.areas' => $this->normalizeLookup(
                    $this->redxList($adapter, $cfg, 'areas'),
                    ['id', 'area_id'], ['name', 'area_name', 'district_name']
                ),
                'redx.pickup_stores' => $this->normalizeLookup(
                    $this->redxList($adapter, $cfg, 'pickupStores'),
                    ['id', 'store_id', 'pickup_store_id'], ['name', 'store_name']
                ),
                'pathao.stores' => $this->normalizeLookup(
                    $adapter->stores($cfg), ['store_id', 'id'], ['store_name', 'name']
                ),
                'pathao.cities' => $this->normalizeLookup(
                    $adapter->cities($cfg), ['city_id', 'id'], ['city_name', 'name']
                ),
                'pathao.zones' => $this->normalizeLookup(
                    $adapter->zones($cfg, (int) $request->input('parent_id', 0)),
                    ['zone_id', 'id'], ['zone_name', 'name']
                ),
                default => throw new CourierException('This lookup is not available for '.$adapter->label().'.'),
            };
        } catch (CourierException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['items' => $items]);
    }

    /**
     * Cancel a booked courier shipment via the provider's official API.
     */
    public function cancelShipment(Request $request, string $orderId)
    {
        $order = Order::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $orderId)->firstOrFail();

        if (!$order->courier_tracking_id || !$order->courier_provider) {
            return response()->json(['message' => 'This order has no courier booking yet.'], 422);
        }

        $data = $request->validate(['reason' => 'sometimes|string|max:255']);

        $config = CourierConfig::where('workspace_id', $request->user()->workspace_id)
            ->where('provider', $order->courier_provider)
            ->first();

        if (!$config) {
            return response()->json(['message' => 'Courier config removed; cannot cancel remotely.'], 422);
        }

        try {
            $adapter = CourierRegistry::make($config->provider);
            $result = $adapter->cancelShipment(
                $order->courier_tracking_id,
                $this->adapterConfig($config),
                $data['reason'] ?? null
            );
        } catch (CourierException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $order->update([
            'courier_status' => $result['status'],
            'courier_meta' => array_merge($order->courier_meta ?? [], $result['meta'] ?? []),
        ]);

        return response()->json([
            'order_id' => $order->id,
            'courier_status' => $order->courier_status,
        ]);
    }

    /**
     * Estimate the delivery charge for an order without booking.
     * Pathao: official price-plan API. RedX: official charge calculator.
     * Steadfast exposes no charge API.
     */
    public function estimate(Request $request, string $orderId)
    {
        $order = Order::where('workspace_id', $request->user()->workspace_id)
            ->where('id', $orderId)->firstOrFail();

        $data = $request->validate([
            'provider' => ['sometimes', Rule::in(['steadfast', 'redx', 'pathao'])],
        ]);

        $config = $this->resolveConfig($request->user()->workspace_id, $data['provider'] ?? $order->courier_provider);
        if (!$config) {
            return response()->json(['message' => 'No active courier configured.'], 422);
        }

        try {
            $adapter = CourierRegistry::make($config->provider);
            $cfg = $this->adapterConfig($config);

            $result = match ($config->provider) {
                'pathao' => $adapter->estimateCharge($cfg),
                'redx' => $adapter->estimateCharge($cfg, [
                    'cash_collection_amount' => (float) $order->total,
                ]),
                default => throw new CourierException(
                    'Steadfast does not expose a delivery-charge API — the charge is settled at delivery.'
                ),
            };
        } catch (CourierException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json([
            'provider' => $config->provider,
            'estimated_charge' => $result['final_price'],
            'currency' => 'BDT',
        ]);
    }

    protected function adapterConfig(CourierConfig $config): array
    {
        return [
            'credentials' => $config->decryptedCredentials(),
            'settings' => $config->settings ?? [],
        ];
    }

    /** Call a RedX list method and unwrap the common envelope shapes. */
    protected function redxList($adapter, array $cfg, string $method): array
    {
        $data = $adapter->$method($cfg);

        if (is_array($data)) {
            foreach (['areas', 'data', 'stores'] as $key) {
                if (isset($data[$key]) && is_array($data[$key])) {
                    return $data[$key];
                }
            }
        }

        return is_array($data) ? $data : [];
    }

    /**
     * Normalize provider-specific list items to [{id, label}] for pickers.
     */
    protected function normalizeLookup(array $raw, array $idKeys, array $labelKeys): array
    {
        $items = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = null;
            foreach ($idKeys as $key) {
                if (isset($row[$key]) && $row[$key] !== '') {
                    $id = $row[$key];
                    break;
                }
            }
            $parts = [];
            foreach ($labelKeys as $key) {
                if (!empty($row[$key])) {
                    $parts[] = (string) $row[$key];
                }
            }
            if ($id === null && !$parts) {
                continue;
            }
            $items[] = ['id' => $id, 'label' => implode(' — ', array_unique($parts)) ?: (string) $id];
        }

        return $items;
    }

    protected function resolveConfig(string $workspaceId, ?string $provider): ?CourierConfig
    {
        $query = CourierConfig::where('workspace_id', $workspaceId)->where('is_active', true);

        if ($provider) {
            return (clone $query)->where('provider', $provider)->first();
        }

        return (clone $query)->where('is_default', true)->first()
            ?? (clone $query)->first();
    }
}
