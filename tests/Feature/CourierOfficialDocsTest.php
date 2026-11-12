<?php

namespace Tests\Feature;

use App\Models\CourierConfig;
use App\Models\Order;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Courier\PathaoAdapter;
use App\Services\Courier\SteadfastAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Courier adapters aligned with the official provider docs:
 *
 * - Steadfast API V1 (portal.steadfast.com.bd/api/v1):
 *   Api-Key + Secret-Key headers, POST /create_order, GET
 *   /status_by_trackingcode/{code}, POST /return-request/store,
 *   GET /get_balance, GET /fraud_check/{phone}.
 * - Pathao merchant API (api-hermes.pathao.com):
 *   POST /aladdin/api/v1/issue-token with a JSON body (password grant),
 *   5-day token cached + refreshed, POST /aladdin/api/v1/orders,
 *   GET /aladdin/api/v1/orders/{id}/info, price-plan, city/zone/area lists.
 * - RedX Open API (api.redx.com.bd/v1):
 *   API-ACCESS-TOKEN: Bearer <redacted> POST /parcel, GET /parcel/track/{id},
 *   PUT /parcels (cancel), GET /areas, GET /pickup/stores.
 */
class CourierOfficialDocsTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Cache::flush();

        $this->workspace = Workspace::create(['name' => 'Docs Store', 'slug' => 'ds-'.uniqid()]);
        $client = User::create([
            'name' => 'Client', 'email' => 'client-docs@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->clientToken);
    }

    protected function order(array $overrides = []): Order
    {
        return Order::create(array_merge([
            'workspace_id' => $this->workspace->id,
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '+8801712345678',
            'customer_address' => 'House 4, Road 11, Banani, Dhaka 1213',
            'items' => [['name' => 'Shirt', 'price' => 500, 'quantity' => 2]],
            'total' => 1000,
        ], $overrides));
    }

    protected function makeConfig(string $provider, array $credentials, array $settings = []): CourierConfig
    {
        $config = new CourierConfig([
            'workspace_id' => $this->workspace->id,
            'provider' => $provider,
            'is_active' => true,
            'is_default' => true,
            'settings' => $settings,
        ]);
        $config->credentials = $credentials;
        $config->save();

        return $config;
    }

    protected function adapterConfig(CourierConfig $config): array
    {
        return ['credentials' => $config->decryptedCredentials(), 'settings' => $config->settings ?? []];
    }

    // ------------------------------------------------------------------
    // Steadfast (official API V1)
    // ------------------------------------------------------------------

    protected function steadfastFakes(): void
    {
        Http::fake([
            'portal.steadfast.com.bd/api/v1/create_order' => Http::response([
                'status' => 200,
                'message' => 'Consignment has been created successfully.',
                'consignment' => [
                    'consignment_id' => 1424107,
                    'invoice' => 'TB-1001',
                    'tracking_code' => '15BAEB8A',
                    'status' => 'in_review',
                ],
            ], 200),
            'portal.steadfast.com.bd/api/v1/status_by_trackingcode/*' => Http::response([
                'status' => 200,
                'delivery_status' => 'in_review',
            ], 200),
            'portal.steadfast.com.bd/api/v1/get_balance' => Http::response([
                'status' => 200,
                'current_balance' => 15420.50,
            ], 200),
            'portal.steadfast.com.bd/api/v1/return-request/store' => Http::response([
                'status' => 200,
                'id' => 12,
                'consignment_id' => 1424107,
            ], 200),
            'portal.steadfast.com.bd/api/v1/fraud_check/*' => Http::response([
                'total_parcels' => 17,
                'total_delivered' => 7,
                'total_cancelled' => 10,
                'total_fraud_reports' => 0,
            ], 200),
        ]);
    }

    public function test_steadfast_sends_official_payload_and_normalizes_phone(): void
    {
        $this->steadfastFakes();
        $this->makeConfig('steadfast', ['api_key' => 'k', 'secret_key' => 's']);
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])->assertOk();

        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/api/v1/create_order')
            && ($request->data()['invoice'] ?? '') === $order->order_number
            && ($request->data()['recipient_phone'] ?? '') === '01712345678' // +88017... normalized
            && ($request->data()['cod_amount'] ?? 0) == 1000
            && str_contains($request->data()['item_description'] ?? '', 'Shirt x2')
            && $request->header('Api-Key')[0] === 'k'
            && $request->header('Secret-Key')[0] === 's'
        );
    }

    public function test_steadfast_validation_errors_surface_field_details(): void
    {
        Http::fake([
            'portal.steadfast.com.bd/api/v1/create_order' => Http::response([
                'status' => 422,
                'message' => 'Validation failed.',
                'errors' => ['recipient_phone' => ['The phone number is invalid.']],
            ], 422),
        ]);
        $this->makeConfig('steadfast', ['api_key' => 'k', 'secret_key' => 's']);
        $order = $this->order();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])
            ->assertStatus(502)->json();

        $this->assertStringContainsString('recipient_phone', $body['message']);
        $this->assertStringContainsString('invalid', $body['message']);
    }

    public function test_steadfast_test_connection_reports_balance(): void
    {
        $this->steadfastFakes();
        $this->makeConfig('steadfast', ['api_key' => 'k', 'secret_key' => 's']);

        $body = $this->auth()->postJson('/api/client/couriers/test', ['provider' => 'steadfast'])
            ->assertOk()->json();

        $this->assertTrue($body['ok']);
        $this->assertStringContainsString('15,420.50', $body['detail']);
    }

    public function test_steadfast_test_connection_fails_on_bad_credentials(): void
    {
        Http::fake([
            'portal.steadfast.com.bd/api/v1/get_balance' => Http::response([
                'status' => 401, 'message' => 'Unauthorized.',
            ], 401),
        ]);
        $this->makeConfig('steadfast', ['api_key' => 'bad', 'secret_key' => 'bad']);

        $body = $this->auth()->postJson('/api/client/couriers/test', ['provider' => 'steadfast'])
            ->assertStatus(502)->json();

        $this->assertFalse($body['ok']);
        $this->assertStringContainsString('Unauthorized', $body['message']);
    }

    public function test_steadfast_cancel_shipment_uses_return_request_api(): void
    {
        $this->steadfastFakes();
        $this->makeConfig('steadfast', ['api_key' => 'k', 'secret_key' => 's']);
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])->assertOk();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/cancel-shipment", [
            'reason' => 'Customer changed mind',
        ])->assertOk()->json();

        $this->assertEquals('cancel_requested', $body['courier_status']);

        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/return-request/store')
            && ($request->data()['identifier'] ?? '') === '15BAEB8A'
            && ($request->data()['identifier_type'] ?? '') === 'tracking_code'
            && ($request->data()['reason'] ?? '') === 'Customer changed mind'
        );
    }

    public function test_steadfast_fraud_check_returns_official_shape(): void
    {
        $this->steadfastFakes();
        $config = $this->makeConfig('steadfast', ['api_key' => 'k', 'secret_key' => 's']);

        $result = (new SteadfastAdapter)->fraudCheck('01712345678', $this->adapterConfig($config));

        $this->assertEquals(17, $result['total_parcels']);
        $this->assertEquals(7, $result['total_delivered']);
        $this->assertEquals(10, $result['total_cancelled']);
        $this->assertEquals(0, $result['total_fraud_reports']);
    }

    // ------------------------------------------------------------------
    // Pathao (official merchant API)
    // ------------------------------------------------------------------

    protected function pathaoTokenFake(): void
    {
        Http::fake([
            'api-hermes.pathao.com/aladdin/api/v1/issue-token' => Http::response([
                'token_type' => 'Bearer',
                'expires_in' => 432000,
                'access_token' => 'pathao-test-token',
                'refresh_token' => 'pathao-refresh-token',
            ], 200),
        ]);
    }

    protected function pathaoFakes(): void
    {
        $this->pathaoTokenFake();
        Http::fake([
            'api-hermes.pathao.com/aladdin/api/v1/orders' => Http::response([
                'message' => 'Order Created Successfully',
                'type' => 'success',
                'code' => 200,
                'data' => [
                    'consignment_id' => 'DL121224VS8TTJ',
                    'merchant_order_id' => 'TB-1001',
                    'order_status' => 'Pending',
                    'delivery_fee' => 80,
                ],
            ], 200),
            'api-hermes.pathao.com/aladdin/api/v1/orders/*/info' => Http::response([
                'message' => 'Order info',
                'type' => 'success',
                'code' => 200,
                'data' => [
                    'consignment_id' => 'DL121224VS8TTJ',
                    'order_status' => 'Pending',
                    'order_status_slug' => 'pending',
                    'updated_at' => '2026-10-03 15:11:40',
                ],
            ], 200),
            'api-hermes.pathao.com/aladdin/api/v1/stores' => Http::response([
                'message' => 'Store list fetched.',
                'type' => 'success',
                'code' => 200,
                'data' => ['data' => [
                    ['store_id' => 12345, 'store_name' => 'Demo Store', 'is_active' => 1],
                ], 'total' => 1],
            ], 200),
            'api-hermes.pathao.com/aladdin/api/v1/city-list' => Http::response([
                'message' => 'City successfully fetched.',
                'type' => 'success',
                'code' => 200,
                'data' => ['data' => [
                    ['city_id' => 1, 'city_name' => 'Dhaka'],
                    ['city_id' => 2, 'city_name' => 'Chittagong'],
                ]],
            ], 200),
            'api-hermes.pathao.com/aladdin/api/v1/merchant/price-plan' => Http::response([
                'message' => 'price',
                'type' => 'success',
                'code' => 200,
                'data' => [
                    'price' => 80, 'discount' => 0, 'promo_discount' => 0,
                    'plan_id' => 69, 'cod_enabled' => 1, 'cod_percentage' => 0.01,
                    'additional_charge' => 0, 'final_price' => 80,
                ],
            ], 200),
        ]);
    }

    protected function pathaoConfig(array $settings = []): CourierConfig
    {
        return $this->makeConfig('pathao', [
            'client_id' => 'cid', 'client_secret' => 'csecret',
            'username' => 'merchant@example.com', 'password' => 'pw',
        ], array_merge(['store_id' => '12345'], $settings));
    }

    public function test_pathao_token_uses_json_body_and_is_cached(): void
    {
        $this->pathaoTokenFake();
        $config = $this->pathaoConfig();
        $adapter = new PathaoAdapter;

        $token = $adapter->accessToken($config->decryptedCredentials(), 'https://api-hermes.pathao.com');
        $this->assertEquals('pathao-test-token', $token);

        // JSON body per official docs (not form-encoded).
        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/issue-token')
            && str_contains($request->header('Content-Type')[0] ?? '', 'application/json')
            && ($request->data()['grant_type'] ?? '') === 'password'
            && ($request->data()['username'] ?? '') === 'merchant@example.com'
        );

        // Second call reuses the cached 5-day token — no second HTTP hit.
        $adapter->accessToken($config->decryptedCredentials(), 'https://api-hermes.pathao.com');
        Http::assertSentCount(1, 'api-hermes.pathao.com/aladdin/api/v1/issue-token');
    }

    public function test_pathao_sends_official_payload_without_guessed_fields(): void
    {
        $this->pathaoFakes();
        $this->pathaoConfig(['default_weight_kg' => '50']); // official max is 10
        $order = $this->order();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])
            ->assertOk()->json();

        $this->assertEquals('DL121224VS8TTJ', $body['tracking_id']);

        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/aladdin/api/v1/orders')
            && !str_contains($request->url(), '/info')
            && ($request->data()['store_id'] ?? 0) === 12345
            && ($request->data()['merchant_order_id'] ?? '') === $order->order_number
            && ($request->data()['recipient_phone'] ?? '') === '01712345678'
            && ($request->data()['item_weight'] ?? 0) == 10.0 // clamped to official 0.5–10
            && !array_key_exists('sender_name', $request->data() ?? [])
            && !array_key_exists('sender_phone', $request->data() ?? [])
            && !array_key_exists('recipient_city', $request->data() ?? []) // auto-detect, not guessed
            && !array_key_exists('recipient_zone', $request->data() ?? [])
            && str_contains($request->data()['item_description'] ?? '', 'Shirt x2')
            && str_starts_with($request->header('Authorization')[0] ?? '', 'Bearer pathao-test-token')
        );

        $order->refresh();
        $this->assertEquals(80.0, (float) ($order->courier_meta['delivery_fee'] ?? 0));
    }

    public function test_pathao_test_connection_lists_stores(): void
    {
        $this->pathaoFakes();
        $this->pathaoConfig();

        $body = $this->auth()->postJson('/api/client/couriers/test', ['provider' => 'pathao'])
            ->assertOk()->json();

        $this->assertTrue($body['ok']);
        $this->assertStringContainsString('1 store', $body['detail']);
    }

    public function test_pathao_lookup_cities_returns_picker_items(): void
    {
        $this->pathaoFakes();
        $this->pathaoConfig();

        $body = $this->auth()->getJson('/api/client/couriers/pathao/lookup?type=cities')
            ->assertOk()->json();

        $this->assertEquals([
            ['id' => 1, 'label' => 'Dhaka'],
            ['id' => 2, 'label' => 'Chittagong'],
        ], $body['items']);
    }

    public function test_pathao_estimate_uses_price_plan(): void
    {
        $this->pathaoFakes();
        $this->pathaoConfig(['recipient_city' => '1', 'recipient_zone' => '1']);
        $order = $this->order();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/estimate-shipment", [])
            ->assertOk()->json();

        $this->assertEquals('pathao', $body['provider']);
        $this->assertEquals(80.0, (float) $body['estimated_charge']);
        $this->assertEquals('BDT', $body['currency']);

        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/merchant/price-plan')
            && ($request->data()['store_id'] ?? 0) === 12345
        );
    }

    public function test_pathao_cancel_reports_api_limitation(): void
    {
        $this->pathaoFakes();
        $this->pathaoConfig();
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])->assertOk();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/cancel-shipment", [])
            ->assertStatus(502)->json();

        $this->assertStringContainsString('merchant dashboard', $body['message']);
    }

    // ------------------------------------------------------------------
    // RedX (official Open API v1)
    // ------------------------------------------------------------------

    protected function redxFakes(): void
    {
        Http::fake([
            'api.redx.com.bd/v1/parcel' => Http::response([
                'tracking_id' => '25A510SA18UXL7',
                'status' => 'success',
            ], 200),
            'api.redx.com.bd/v1/parcel/track/*' => Http::response([
                'tracking' => [
                    ['status' => 'in-transit', 'message_en' => 'Parcel is in transit'],
                ],
            ], 200),
            'api.redx.com.bd/v1/parcels' => Http::response(['status' => 'success'], 200),
            'api.redx.com.bd/v1/areas' => Http::response([
                ['id' => 1, 'name' => 'Mirpur', 'district_name' => 'Dhaka'],
                ['id' => 2, 'name' => 'Uttara', 'district_name' => 'Dhaka'],
            ], 200),
            'api.redx.com.bd/v1/pickup/stores' => Http::response([
                'stores' => [
                    ['id' => 7, 'name' => 'Banani Hub'],
                ],
            ], 200),
        ]);
    }

    protected function redxConfig(array $settings = []): CourierConfig
    {
        return $this->makeConfig('redx', ['api_token' => 'redx-token'], array_merge([
            'pickup_store_id' => '7',
            'delivery_area' => 'Mirpur',
            'delivery_area_id' => '1',
        ], $settings));
    }

    public function test_redx_sends_official_payload_with_value_and_auth_header(): void
    {
        $this->redxFakes();
        $this->redxConfig();
        $order = $this->order();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/ship", ['provider' => 'redx'])
            ->assertOk()->json();

        $this->assertEquals('25A510SA18UXL7', $body['tracking_id']);

        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/v1/parcel')
            && ($request->data()['merchant_invoice_id'] ?? '') === $order->order_number
            && ($request->data()['cash_collection_amount'] ?? '') === '1000'
            && ($request->data()['parcel_weight'] ?? '') === '500' // grams
            && ($request->data()['value'] ?? '') === '1000' // declared value defaults to total
            && ($request->data()['is_closed_box'] ?? null) === false
            && ($request->header('API-ACCESS-TOKEN')[0] ?? '') === 'Bearer redx-token'
        );
    }

    public function test_redx_validation_errors_are_surfaced(): void
    {
        Http::fake([
            'api.redx.com.bd/v1/parcel' => Http::response([
                'validation_errors' => ['customer_phone' => ['Invalid phone number.']],
            ], 422),
        ]);
        $this->redxConfig();
        $order = $this->order();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/ship", ['provider' => 'redx'])
            ->assertStatus(502)->json();

        $this->assertStringContainsString('customer_phone', $body['message']);
    }

    public function test_redx_test_connection_lists_pickup_stores(): void
    {
        $this->redxFakes();
        $this->redxConfig();

        $body = $this->auth()->postJson('/api/client/couriers/test', ['provider' => 'redx'])
            ->assertOk()->json();

        $this->assertTrue($body['ok']);
        $this->assertStringContainsString('1 pickup store', $body['detail']);
    }

    public function test_redx_lookup_areas_returns_picker_items(): void
    {
        $this->redxFakes();
        $this->redxConfig();

        $body = $this->auth()->getJson('/api/client/couriers/redx/lookup?type=areas')
            ->assertOk()->json();

        $this->assertEquals([
            ['id' => 1, 'label' => 'Mirpur — Dhaka'],
            ['id' => 2, 'label' => 'Uttara — Dhaka'],
        ], $body['items']);
    }

    public function test_redx_cancel_shipment_uses_parcels_update_api(): void
    {
        $this->redxFakes();
        $this->redxConfig();
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", ['provider' => 'redx'])->assertOk();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/cancel-shipment", [
            'reason' => 'Wrong address',
        ])->assertOk()->json();

        $this->assertEquals('cancel_requested', $body['courier_status']);

        Http::assertSent(fn ($request) =>
            $request->method() === 'PUT'
            && str_contains($request->url(), '/v1/parcels')
            && ($request->data()['entity_type'] ?? '') === 'parcel-tracking-id'
            && ($request->data()['entity_id'] ?? '') === '25A510SA18UXL7'
            && ($request->data()['update_details']['new_value'] ?? '') === 'cancelled'
            && ($request->data()['update_details']['reason'] ?? '') === 'Wrong address'
        );
    }

    public function test_redx_tracking_reads_official_timeline_shape(): void
    {
        $this->redxFakes();
        $this->redxConfig();
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", ['provider' => 'redx'])->assertOk();

        $body = $this->auth()->getJson("/api/client/orders/{$order->id}/tracking")
            ->assertOk()->json();

        $this->assertEquals('in-transit', $body['courier_status']);
    }
}
