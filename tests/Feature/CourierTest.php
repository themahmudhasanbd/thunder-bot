<?php

namespace Tests\Feature;

use App\Models\CourierConfig;
use App\Models\Order;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Courier\CourierRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Courier integrations: encrypted per-workspace configs, shipment booking
 * via provider adapters, and live tracking refresh.
 */
class CourierTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');

        $this->workspace = Workspace::create(['name' => 'Courier Store', 'slug' => 'cs-'.uniqid()]);
        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        Http::fake([
            // Steadfast create_order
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
            // Steadfast tracking
            'portal.steadfast.com.bd/api/v1/status_by_trackingcode/*' => Http::response([
                'delivery_status' => 'delivered',
            ], 200),
            // RedX parcel create
            'api.redx.com.bd/v1/parcel' => Http::response([
                'tracking_id' => '25A510SA18UXL7',
            ], 200),
        ]);
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->clientToken);
    }

    protected function order(): Order
    {
        return Order::create([
            'workspace_id' => $this->workspace->id,
            'customer_name' => 'Rahim',
            'customer_phone' => '01712345678',
            'customer_address' => 'Dhanmondi, Dhaka',
            'items' => [['name' => 'Shirt', 'price' => 500, 'quantity' => 2]],
            'total' => 1000,
        ]);
    }

    protected function steadfastConfig(): CourierConfig
    {
        $config = new CourierConfig([
            'workspace_id' => $this->workspace->id,
            'provider' => 'steadfast',
            'is_active' => true,
            'is_default' => true,
            'settings' => ['note' => 'Call before delivery'],
        ]);
        $config->credentials = ['api_key' => 'k', 'secret_key' => 's'];
        $config->save();

        return $config;
    }

    public function test_catalog_lists_three_providers(): void
    {
        $body = $this->auth()->getJson('/api/client/couriers/catalog')->assertOk()->json();

        $names = array_column($body['providers'], 'name');
        $this->assertEquals(['steadfast', 'redx', 'pathao'], $names);

        $registry = CourierRegistry::adapters();
        $this->assertArrayHasKey('steadfast', $registry);
        $this->assertArrayHasKey('redx', $registry);
        $this->assertArrayHasKey('pathao', $registry);
    }

    public function test_credentials_are_stored_encrypted_and_never_returned(): void
    {
        $this->auth()->postJson('/api/client/couriers', [
            'provider' => 'steadfast',
            'credentials' => ['api_key' => 'secret-api-key', 'secret_key' => 'secret-secret'],
            'is_default' => true,
        ])->assertCreated();

        $config = CourierConfig::firstOrFail();
        // Stored value is ciphertext, not the raw secret.
        $this->assertStringNotContainsString('secret-api-key', $config->getAttributes()['credentials']);
        $this->assertEquals('secret-api-key', $config->decryptedCredentials()['api_key']);

        // API never leaks credentials.
        $body = $this->auth()->getJson('/api/client/couriers')->assertOk()->json();
        $this->assertArrayNotHasKey('credentials', $body['configs'][0]);
        $this->assertTrue($body['configs'][0]['has_credentials']);
    }

    public function test_ship_books_steadfast_and_updates_order(): void
    {
        $this->steadfastConfig();
        $order = $this->order();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])
            ->assertOk()->json();

        $this->assertEquals('15BAEB8A', $body['tracking_id']);
        $this->assertEquals('steadfast', $body['provider']);

        $order->refresh();
        $this->assertEquals('15BAEB8A', $order->courier_tracking_id);
        $this->assertEquals('steadfast', $order->courier_provider);
        $this->assertEquals('in_review', $order->courier_status);
        $this->assertNotNull($order->courier_booked_at);

        // The invoice sent to Steadfast is our order number.
        Http::assertSent(fn ($request) =>
            str_contains($request->url(), 'portal.steadfast.com.bd/api/v1/create_order')
            && ($request->data()['invoice'] ?? '') === $order->order_number
            && (float) ($request->data()['cod_amount'] ?? 0) === 1000.0
        );
    }

    public function test_ship_is_idempotent_per_order(): void
    {
        $this->steadfastConfig();
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])->assertOk();
        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])
            ->assertStatus(422)
            ->assertJsonFragment(['tracking_id' => '15BAEB8A']);
    }

    public function test_ship_without_config_returns_helpful_error(): void
    {
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'No active courier configured. Add one in Settings → Couriers first.']);
    }

    public function test_tracking_refreshes_live_status(): void
    {
        $this->steadfastConfig();
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/ship", [])->assertOk();

        $body = $this->auth()->getJson("/api/client/orders/{$order->id}/tracking")
            ->assertOk()->json();

        $this->assertEquals('delivered', $body['courier_status']);
        $this->assertEquals('delivered', $order->fresh()->courier_status);
    }

    public function test_other_workspace_cannot_ship_order(): void
    {
        $this->steadfastConfig();
        $order = $this->order();

        $other = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        $otherUser = User::create([
            'name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $other->id,
        ]);
        $otherToken = $otherUser->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->postJson("/api/client/orders/{$order->id}/ship", [])
            ->assertNotFound();
    }
}
