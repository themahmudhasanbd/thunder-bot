<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Config::set('app.url', 'https://bot.thundernexus.com');

        $this->workspace = Workspace::create(['name' => 'Pay Store', 'slug' => 'ps-'.uniqid()]);
        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->clientToken);
    }

    protected function method(array $over = []): PaymentMethod
    {
        return PaymentMethod::create(array_merge([
            'workspace_id' => $this->workspace->id,
            'provider' => 'bkash',
            'account_type' => 'personal',
            'account_number' => '01712345678',
            'is_active' => true,
            'is_default' => true,
        ], $over));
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

    public function test_method_crud_validates_bd_mobile_number(): void
    {
        $this->auth()->postJson('/api/client/payment-methods', [
            'provider' => 'bkash',
            'account_type' => 'personal',
            'account_number' => '12345',
        ])->assertStatus(422);

        $body = $this->auth()->postJson('/api/client/payment-methods', [
            'provider' => 'bkash',
            'account_type' => 'personal',
            'account_number' => '01712345678',
            'is_default' => true,
        ])->assertCreated()->json();

        $this->assertEquals('01712345678', $body['method']['account_number']);

        // Second default clears the first.
        $this->auth()->postJson('/api/client/payment-methods', [
            'provider' => 'nagad',
            'account_type' => 'personal',
            'account_number' => '01812345678',
            'is_default' => true,
        ])->assertCreated();

        $this->assertFalse(PaymentMethod::where('account_number', '01712345678')->first()->is_default);

        $methods = $this->auth()->getJson('/api/client/payment-methods')->assertOk()->json();
        $this->assertCount(2, $methods['methods']);
    }

    public function test_create_payment_request_for_order_returns_link_and_instructions(): void
    {
        $this->method();
        $order = $this->order();

        $body = $this->auth()->postJson("/api/client/orders/{$order->id}/payment-request", [
            'amount' => 200,
        ])->assertCreated()->json();

        $this->assertStringStartsWith('https://bot.thundernexus.com/pay/', $body['pay_url']);
        $this->assertStringContainsString('01712345678', $body['instructions']);
        $this->assertStringContainsString('৳200', $body['instructions']);
        $this->assertStringContainsString($order->order_number, $body['instructions']);

        $order->refresh();
        $this->assertEquals('pending', $order->advance_status);
        $this->assertEquals(200.0, (float) $order->advance_amount);

        // Duplicate open request rejected.
        $this->auth()->postJson("/api/client/orders/{$order->id}/payment-request", [
            'amount' => 200,
        ])->assertStatus(422);
    }

    public function test_request_requires_configured_method(): void
    {
        $order = $this->order();

        $this->auth()->postJson("/api/client/orders/{$order->id}/payment-request", [
            'amount' => 200,
        ])->assertStatus(422)
          ->assertJsonFragment(['message' => 'No active payment method configured. Add a bKash/Nagad/Rocket number in Payments first.']);
    }

    public function test_trxid_confirm_moves_to_verifying_then_verify_pays(): void
    {
        $this->method();
        $request = PaymentService::createRequest($this->workspace->id, 200, 'bkash', $order = $this->order());

        // Public confirm with a TrxID.
        $this->postJson("/api/pay/{$request->token}/confirm", ['trx_id' => '9hxk7p2m4q'])
            ->assertOk()
            ->assertJsonFragment(['status' => 'verifying']);

        $this->assertEquals('verifying', $request->fresh()->status);
        $this->assertEquals('9HXK7P2M4Q', $request->fresh()->trx_id);
        $this->assertEquals('verifying', $order->fresh()->advance_status);

        // Store verifies.
        $body = $this->auth()->postJson("/api/client/payment-requests/{$request->id}/verify", [])
            ->assertOk()->json();
        $this->assertEquals('paid', $body['request']['status']);
        $this->assertEquals('paid', $order->fresh()->advance_status);

        // Confirming again is rejected.
        $this->postJson("/api/pay/{$request->token}/confirm", ['trx_id' => 'ABCDEFGH'])
            ->assertStatus(422);
    }

    public function test_invalid_trxid_rejected(): void
    {
        $this->method();
        $request = PaymentService::createRequest($this->workspace->id, 200, 'bkash');

        $this->postJson("/api/pay/{$request->token}/confirm", ['trx_id' => 'abc'])
            ->assertStatus(422);
        $this->postJson("/api/pay/{$request->token}/confirm", ['trx_id' => 'has spaces!!'])
            ->assertStatus(422);
    }

    public function test_expired_request_shows_expired(): void
    {
        $this->method();
        $request = PaymentService::createRequest($this->workspace->id, 200, 'bkash', null, null, 48);
        $request->update(['expires_at' => now()->subHour()]);

        $body = $this->getJson("/api/pay/{$request->token}")->assertOk()->json();
        $this->assertEquals('expired', $body['status']);
    }

    public function test_cancel_syncs_order(): void
    {
        $this->method();
        $order = $this->order();
        $request = PaymentService::createRequest($this->workspace->id, 200, 'bkash', $order);

        $this->auth()->postJson("/api/client/payment-requests/{$request->id}/cancel")
            ->assertOk()
            ->assertJsonFragment(['status' => 'cancelled']);

        $this->assertEquals('none', $order->fresh()->advance_status);
    }

    public function test_other_workspace_cannot_touch_requests(): void
    {
        $this->method();
        $request = PaymentService::createRequest($this->workspace->id, 200, 'bkash');

        $other = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        $otherUser = User::create([
            'name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $other->id,
        ]);
        $otherToken = $otherUser->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->postJson("/api/client/payment-requests/{$request->id}/verify", [])
            ->assertNotFound();
    }

    public function test_public_show_hides_token_and_internals(): void
    {
        $this->method();
        $request = PaymentService::createRequest($this->workspace->id, 200, 'bkash');

        $body = $this->getJson("/api/pay/{$request->token}")->assertOk()->json();

        $this->assertEquals('01712345678', $body['account_number']);
        $this->assertArrayNotHasKey('token', $body);
        $this->assertArrayNotHasKey('workspace_id', $body);

        $this->getJson('/api/pay/does-not-exist')->assertNotFound();
    }
}
