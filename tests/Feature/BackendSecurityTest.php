<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Backend security workstream (2026-10-04): CSV formula injection,
 * throttle isolation/coverage, 2FA challenge replay, token ability gates,
 * cross-workspace scoping, personal-token lifetime setting.
 */
class BackendSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $wsA;
    private Workspace $wsB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wsA = Workspace::create(['name' => 'Store A', 'slug' => 'store-a']);
        $this->wsB = Workspace::create(['name' => 'Store B', 'slug' => 'store-b']);
    }

    private function client(string $email, Workspace $ws, array $abilities = ['*']): array
    {
        $user = User::create([
            'name' => 'Client', 'email' => $email,
            'password' => 'secret-password-1', 'role' => 'client',
            'workspace_id' => $ws->id,
        ]);

        return ['Authorization' => 'Bearer '.$user->createToken('t', $abilities)->plainTextToken];
    }

    /**
     * Laravel reuses the app (and its singleton Sanctum guard) across HTTP
     * calls within one test: after an authenticated request, $request->user()
     * keeps returning the first user even when a different Bearer token is
     * sent. Forget the guard when switching tokens mid-test.
     */
    private function freshGuard(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function admin(array $abilities = ['*']): array
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin-'.uniqid().'@example.com',
            'password' => 'secret-password-1', 'role' => 'admin',
        ]);

        return ['Authorization' => 'Bearer '.$user->createToken('t', $abilities)->plainTextToken];
    }

    private function order(Workspace $ws, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'workspace_id' => $ws->id,
            'customer_name' => 'Normal Name',
            'customer_phone' => '01700000000',
            'customer_address' => 'Dhaka',
            'items' => [['name' => 'Widget', 'qty' => 1]],
            'total' => 100, 'currency' => '৳',
        ], $overrides));
    }

    // -------------------------------------------------- CSV injection

    public function test_client_order_export_escapes_formula_cells(): void
    {
        $this->order($this->wsA, [
            'customer_name' => '=HYPERLINK("http://evil.example","click")',
            'customer_phone' => '+8801711111111',
            'customer_address' => '@malicious',
            'items' => [['name' => '-2+3+cmd', 'qty' => 1]],
        ]);

        $csv = $this->get('/api/client/orders/export', $this->client('a@example.com', $this->wsA))
            ->assertOk()->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+8801711111111", $csv);
        $this->assertStringContainsString("'@malicious", $csv);
        $this->assertStringContainsString("'-2+3+cmd", $csv);
        $this->assertStringNotContainsString("\n=HYPERLINK", $csv);
    }

    public function test_admin_order_export_escapes_formula_cells(): void
    {
        $this->order($this->wsA, ['customer_name' => '=1+1']);

        $csv = $this->get('/api/admin/orders/export', $this->admin())
            ->assertOk()->streamedContent();

        $this->assertStringContainsString("'=1+1", $csv);
    }

    public function test_catalog_export_escapes_formula_cells(): void
    {
        $this->wsA->productSources()->create([
            'name' => 'Catalog', 'type' => 'manual',
            'config' => ['catalog' => [
                ['id' => 'p1', 'name' => '=cmd|\'/c calc\'!A0', 'price' => 10],
            ]],
        ]);

        $csv = $this->get('/api/client/product-source/export', $this->client('a@example.com', $this->wsA))
            ->assertOk()->streamedContent();

        $this->assertStringContainsString("'=cmd|", $csv);
    }

    public function test_csv_export_leaves_benign_cells_untouched(): void
    {
        $this->order($this->wsA, ['customer_name' => 'Rahim Uddin', 'customer_phone' => '01700000000']);

        $csv = $this->get('/api/client/orders/export', $this->client('a@example.com', $this->wsA))
            ->assertOk()->streamedContent();

        $this->assertStringContainsString('Rahim Uddin', $csv);
        $this->assertStringNotContainsString("'Rahim", $csv);
    }

    // -------------------------------------------------- throttles

    public function test_reset_password_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/reset-password', [
                'email' => 'nobody@example.com', 'token' => 'x',
                'new_password' => 'new-password-1', 'new_password_confirmation' => 'new-password-1',
            ])->assertStatus(422); // validation/token failure, not throttle
        }

        $this->postJson('/api/auth/reset-password', [
            'email' => 'nobody@example.com', 'token' => 'x',
            'new_password' => 'new-password-1', 'new_password_confirmation' => 'new-password-1',
        ])->assertStatus(429);
    }

    public function test_pay_online_throttle_is_isolated_from_group_bucket(): void
    {
        $headers = $this->client('a@example.com', $this->wsA);

        // 10 hits burn only the pay-online bucket (404s still count).
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/client/invoices/does-not-exist/pay-online', [], $headers)
                ->assertNotFound();
        }
        $this->postJson('/api/client/invoices/does-not-exist/pay-online', [], $headers)
            ->assertStatus(429);

        // The shared group bucket must be unaffected.
        $this->getJson('/api/me', $headers)->assertOk();
    }

    public function test_playground_chat_is_rate_limited(): void
    {
        $headers = $this->client('a@example.com', $this->wsA);

        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/client/playground/chat', ['message' => 'hi'], $headers);
        }

        $this->postJson('/api/client/playground/chat', ['message' => 'hi'], $headers)
            ->assertStatus(429);
    }

    // -------------------------------------------------- 2FA replay

    public function test_two_factor_challenge_cannot_be_replayed(): void
    {
        $user = User::create([
            'name' => 'TOTP', 'email' => 'totp@example.com',
            'password' => 'secret-password-1', 'role' => 'client',
            'workspace_id' => $this->wsA->id,
        ]);
        $secret = TwoFactorService::generateSecret();
        $user->totp_secret = $secret;
        $user->totp_enabled = true;
        $user->save();

        $challenge = $this->postJson('/api/login', [
            'email' => 'totp@example.com', 'password' => 'secret-password-1',
        ])->assertStatus(202)->json('challenge');

        $code = (new Google2FA())->getCurrentOtp($secret);

        // First use mints a token.
        $this->postJson('/api/auth/2fa/verify', ['challenge' => $challenge, 'code' => $code])
            ->assertOk()->assertJsonStructure(['token']);

        // Replay of the same challenge is rejected, even with a valid code.
        $this->postJson('/api/auth/2fa/verify', ['challenge' => $challenge, 'code' => $code])
            ->assertStatus(422)
            ->assertJson(['message' => 'Invalid or expired challenge.']);
    }

    // -------------------------------------------------- ability gates

    public function test_restricted_token_rejected_on_admin_routes(): void
    {
        $this->getJson('/api/admin/workspaces', $this->admin(['mcp:read']))->assertForbidden();
        $this->freshGuard();
        $this->getJson('/api/admin/workspaces', $this->admin(['*']))->assertOk();
    }

    public function test_restricted_token_rejected_on_client_routes(): void
    {
        $this->getJson('/api/client/overview', $this->client('a@example.com', $this->wsA, ['mcp:read']))
            ->assertForbidden();
        $this->freshGuard();
        $this->getJson('/api/client/overview', $this->client('b@example.com', $this->wsA, ['*']))
            ->assertOk();
    }

    public function test_mcp_endpoint_rejects_admin_role_token(): void
    {
        $this->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping',
        ], $this->admin(['*']))->assertForbidden();
    }

    // -------------------------------------------------- cross-workspace

    public function test_client_a_cannot_read_client_b_order(): void
    {
        $orderB = $this->order($this->wsB);

        $this->getJson('/api/client/orders/'.$orderB->id, $this->client('a@example.com', $this->wsA))
            ->assertForbidden();
    }

    public function test_client_a_cannot_update_client_b_order(): void
    {
        $orderB = $this->order($this->wsB);

        $this->putJson('/api/client/orders/'.$orderB->id, ['status' => 'cancelled'],
            $this->client('a@example.com', $this->wsA))->assertForbidden();

        $this->assertNotEquals('cancelled', $orderB->fresh()->status);
    }

    public function test_client_a_order_export_contains_only_own_orders(): void
    {
        $this->order($this->wsA, ['customer_name' => 'Only A']);
        $this->order($this->wsB, ['customer_name' => 'Only B']);

        $csv = $this->get('/api/client/orders/export', $this->client('a@example.com', $this->wsA))
            ->assertOk()->streamedContent();

        $this->assertStringContainsString('Only A', $csv);
        $this->assertStringNotContainsString('Only B', $csv);
    }

    // -------------------------------------------------- auth behavior

    public function test_uddoktapay_webhook_is_csrf_exempt(): void
    {
        // Regression: the gateway cannot send a Laravel CSRF token; without
        // the exemption every delivery 419s before the API-key check runs.
        $ref = new \ReflectionProperty(
            \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
            'neverVerify'
        );
        $neverVerify = $ref->getValue();

        $this->assertContains('webhooks/uddoktapay', $neverVerify);
        $this->assertContains('webhooks/messenger', $neverVerify);
    }

    public function test_login_with_unknown_email_returns_401(): void
    {
        $this->postJson('/api/login', [
            'email' => 'ghost@example.com', 'password' => 'whatever-123',
        ])->assertStatus(401)->assertJson(['message' => 'Invalid credentials.']);
    }

    public function test_personal_token_default_lifetime_uses_platform_setting(): void
    {
        PlatformSetting::set('token_lifetime_days', 30);

        $headers = $this->client('a@example.com', $this->wsA);
        $res = $this->postJson('/api/auth/tokens', ['name' => 't'], $headers)
            ->assertCreated()->json();

        $expires = new \DateTimeImmutable($res['expires_at']);
        $days = (int) $expires->diff(new \DateTimeImmutable())->format('%a');
        $this->assertTrue($days >= 29 && $days <= 30, "expected ~30 days, got {$days}");

        // Explicit choice still wins.
        $res2 = $this->postJson('/api/auth/tokens', ['name' => 't2', 'expires_in_days' => 7], $headers)
            ->assertCreated()->json();
        $days2 = (int) (new \DateTimeImmutable($res2['expires_at']))->diff(new \DateTimeImmutable())->format('%a');
        $this->assertTrue($days2 >= 6 && $days2 <= 7, "expected ~7 days, got {$days2}");
    }
}
