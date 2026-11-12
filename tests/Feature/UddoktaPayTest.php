<?php

namespace Tests\Feature;

use App\Models\BillingAuditLog;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Receipt;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\UddoktaPayService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UddoktaPayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret', 'role' => 'admin', 'is_active' => true,
        ]);
    }

    private function workspace(string $name = 'Shop'): Workspace
    {
        return Workspace::create(['name' => $name, 'slug' => 'ws-'.uniqid()]);
    }

    private function clientToken(Workspace $workspace): string
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client-'.$workspace->id.'@example.com',
            'password' => 'secret', 'role' => 'client',
            'workspace_id' => $workspace->id, 'is_active' => true,
        ]);

        return $user->createToken('t')->plainTextToken;
    }

    private function auth(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function basicPlan(): Plan
    {
        return Plan::where('slug', 'basic')->firstOrFail();
    }

    private function openInvoice(Workspace $ws, array $overrides = []): Invoice
    {
        return Invoice::create(array_merge([
            'number' => 'INV-2026-'.uniqid(),
            'workspace_id' => $ws->id,
            'plan_id' => $this->basicPlan()->id,
            'amount' => 499,
            'status' => 'issued',
            'due_at' => now()->addDays(3),
            'issued_at' => now(),
        ], $overrides));
    }

    private function clearUddoktaSettings(): void
    {
        PlatformSetting::where('key', 'like', 'uddoktapay_%')->delete();
    }

    private function webhookKey(): string
    {
        return UddoktaPayService::SANDBOX_TEST_KEY;
    }

    // ------------------------------------------------------------------
    // POST /api/client/invoices/{invoice}/pay-online
    // ------------------------------------------------------------------

    public function test_pay_online_happy_path_returns_payment_url(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        $token = $this->clientToken($ws);
        $invoice = $this->openInvoice($ws);

        Http::fake([
            '*checkout-v2*' => Http::response([
                'status' => true,
                'payment_url' => 'https://sandbox.uddoktapay.com/pay/abc123',
            ], 200),
        ]);

        $this->auth($token)
            ->postJson("/api/client/invoices/{$invoice->id}/pay-online")
            ->assertOk()
            ->assertJson(['payment_url' => 'https://sandbox.uddoktapay.com/pay/abc123']);

        // Nothing is fulfilled up-front — the webhook does that.
        $this->assertEquals('issued', $invoice->fresh()->status);
        $this->assertFalse(SubscriptionPayment::where('invoice_id', $invoice->id)->exists());
    }

    public function test_pay_online_not_configured_returns_503(): void
    {
        $this->clearUddoktaSettings();
        $ws = $this->workspace();
        $token = $this->clientToken($ws);
        $invoice = $this->openInvoice($ws);

        $this->auth($token)
            ->postJson("/api/client/invoices/{$invoice->id}/pay-online")
            ->assertStatus(503)
            ->assertJson(['code' => 'uddoktapay_not_configured']);
    }

    public function test_pay_online_paid_invoice_returns_422(): void
    {
        $ws = $this->workspace();
        $token = $this->clientToken($ws);
        $invoice = $this->openInvoice($ws, ['status' => 'paid', 'paid_at' => now()]);

        Http::fake();

        $this->auth($token)
            ->postJson("/api/client/invoices/{$invoice->id}/pay-online")
            ->assertStatus(422)
            ->assertJson(['code' => 'invoice_not_payable']);
    }

    public function test_pay_online_other_workspace_invoice_returns_404(): void
    {
        $ws = $this->workspace();
        $token = $this->clientToken($ws);
        $other = $this->workspace('Other');
        $invoice = $this->openInvoice($other);

        Http::fake();

        $this->auth($token)
            ->postJson("/api/client/invoices/{$invoice->id}/pay-online")
            ->assertNotFound();
    }

    // ------------------------------------------------------------------
    // POST /webhooks/uddoktapay
    // ------------------------------------------------------------------

    public function test_webhook_wrong_api_key_returns_401_and_fulfills_nothing(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        $invoice = $this->openInvoice($ws, ['uddoktapay_invoice_id' => 'UDDPAY-INV-401']);

        Http::fake();

        $this->withHeader('RT-UDDOKTAPAY-API-KEY', 'wrong-key')
            ->postJson('/webhooks/uddoktapay', ['invoice_id' => 'UDDPAY-INV-401'])
            ->assertStatus(401);

        $this->assertEquals('issued', $invoice->fresh()->status);
        $this->assertFalse(SubscriptionPayment::where('invoice_id', $invoice->id)->exists());
        $this->assertFalse(Receipt::where('invoice_id', $invoice->id)->exists());
    }

    public function test_webhook_completed_fulfills_invoice_receipt_subscription_audit(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        $invoice = $this->openInvoice($ws, ['uddoktapay_invoice_id' => 'UDDPAY-INV-OK']);

        Http::fake([
            '*verify-payment*' => Http::response([
                'status' => 'COMPLETED',
                'amount' => '499.00',
                'payment_method' => 'bKash',
                'transaction_id' => 'TRX-UDD-001',
                'sender_number' => '01700000000',
                'metadata' => ['invoice_id' => $invoice->id],
            ], 200),
        ]);

        $this->withHeader('RT-UDDOKTAPAY-API-KEY', $this->webhookKey())
            ->postJson('/webhooks/uddoktapay', ['invoice_id' => 'UDDPAY-INV-OK', 'status' => 'COMPLETED'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertEquals('paid', $invoice->fresh()->status);

        $payment = SubscriptionPayment::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertEquals('uddoktapay', $payment->method);
        $this->assertEquals('verified', $payment->status);
        $this->assertEquals('TRX-UDD-001', $payment->trx_id);
        $this->assertNull($payment->verified_by);

        $receipt = Receipt::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertStringStartsWith('REC-', $receipt->number);

        $subscription = Subscription::where('workspace_id', $ws->id)->whereNull('superseded_at')->firstOrFail();
        $this->assertEquals('active', $subscription->status);

        $this->assertTrue(BillingAuditLog::where('workspace_id', $ws->id)
            ->where('action', 'payment_verified')->exists());
    }

    public function test_webhook_double_delivery_issues_exactly_one_receipt(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        $invoice = $this->openInvoice($ws, ['uddoktapay_invoice_id' => 'UDDPAY-INV-DBL']);

        Http::fake([
            '*verify-payment*' => Http::response([
                'status' => 'COMPLETED',
                'amount' => '499.00',
                'payment_method' => 'bKash',
                'transaction_id' => 'TRX-UDD-DBL',
                'sender_number' => '01700000000',
            ], 200),
        ]);

        $headers = ['RT-UDDOKTAPAY-API-KEY' => $this->webhookKey()];
        $payload = ['invoice_id' => 'UDDPAY-INV-DBL', 'status' => 'COMPLETED'];

        $this->withHeaders($headers)->postJson('/webhooks/uddoktapay', $payload)->assertOk();
        $this->withHeaders($headers)->postJson('/webhooks/uddoktapay', $payload)->assertOk();

        $this->assertEquals(1, Receipt::where('invoice_id', $invoice->id)->count());
        $this->assertEquals(1, SubscriptionPayment::where('invoice_id', $invoice->id)->count());
        $this->assertEquals('paid', $invoice->fresh()->status);
    }

    public function test_webhook_pending_leaves_invoice_open(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        $invoice = $this->openInvoice($ws, ['uddoktapay_invoice_id' => 'UDDPAY-INV-PEND']);

        Http::fake([
            '*verify-payment*' => Http::response(['status' => 'PENDING'], 200),
        ]);

        $this->withHeader('RT-UDDOKTAPAY-API-KEY', $this->webhookKey())
            ->postJson('/webhooks/uddoktapay', ['invoice_id' => 'UDDPAY-INV-PEND', 'status' => 'PENDING'])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $this->assertEquals('issued', $invoice->fresh()->status);
        $this->assertFalse(Receipt::where('invoice_id', $invoice->id)->exists());
        $this->assertFalse(SubscriptionPayment::where('invoice_id', $invoice->id)->exists());
    }

    public function test_webhook_matches_invoice_via_charge_metadata(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        // No gateway invoice id stored — only our UUID in the metadata.
        $invoice = $this->openInvoice($ws);

        Http::fake([
            '*verify-payment*' => Http::response([
                'status' => 'COMPLETED',
                'amount' => '499.00',
                'payment_method' => 'Nagad',
                'transaction_id' => 'TRX-UDD-META',
            ], 200),
        ]);

        $this->withHeader('RT-UDDOKTAPAY-API-KEY', $this->webhookKey())
            ->postJson('/webhooks/uddoktapay', [
                'invoice_id' => 'UDDPAY-INV-META',
                'metadata' => ['invoice_id' => $invoice->id, 'workspace_id' => $ws->id],
            ])
            ->assertOk();

        $this->assertEquals('paid', $invoice->fresh()->status);
        // Gateway id backfilled for future deliveries.
        $this->assertEquals('UDDPAY-INV-META', $invoice->fresh()->uddoktapay_invoice_id);
    }

    // ------------------------------------------------------------------
    // uddoktapay_enabled flags
    // ------------------------------------------------------------------

    public function test_client_billing_flag_reflects_enabled_setting(): void
    {
        $ws = $this->workspace();
        $token = $this->clientToken($ws);

        $this->auth($token)->getJson('/api/client/billing')
            ->assertOk()
            ->assertJson(['uddoktapay_enabled' => true]);

        $this->auth($token)->getJson('/api/client/invoices')
            ->assertOk()
            ->assertJson(['uddoktapay_enabled' => true]);

        PlatformSetting::set('uddoktapay_enabled', false);

        $this->auth($token)->getJson('/api/client/billing')
            ->assertOk()
            ->assertJson(['uddoktapay_enabled' => false]);

        $this->auth($token)->getJson('/api/client/invoices')
            ->assertOk()
            ->assertJson(['uddoktapay_enabled' => false]);
    }

    // ------------------------------------------------------------------
    // Admin platform-settings: write-only API key
    // ------------------------------------------------------------------

    public function test_platform_settings_never_exposes_raw_api_key(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('t')->plainTextToken;
        $raw = UddoktaPayService::SANDBOX_TEST_KEY;

        $response = $this->auth($token)->getJson('/api/admin/platform-settings')->assertOk();

        $response->assertJsonPath('settings.uddoktapay_api_key_masked', '****'.substr($raw, -4));
        $this->assertStringNotContainsString($raw, $response->getContent());
        $this->assertArrayNotHasKey('uddoktapay_api_key', $response->json('settings'));
    }

    public function test_platform_settings_put_empty_key_keeps_existing(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('t')->plainTextToken;
        $before = PlatformSetting::get('uddoktapay_api_key');

        $this->auth($token)->putJson('/api/admin/platform-settings', [
            'uddoktapay_api_key' => '',
        ])->assertOk();

        $this->assertEquals($before, PlatformSetting::get('uddoktapay_api_key'));

        // Echoing the masked placeholder back also keeps the key.
        $this->auth($token)->putJson('/api/admin/platform-settings', [
            'uddoktapay_api_key' => '****'.substr((string) $before, -4),
        ])->assertOk();

        $this->assertEquals($before, PlatformSetting::get('uddoktapay_api_key'));
    }

    public function test_platform_settings_put_new_key_replaces(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('t')->plainTextToken;

        $this->auth($token)->putJson('/api/admin/platform-settings', [
            'uddoktapay_enabled' => true,
            'uddoktapay_sandbox' => false,
            'uddoktapay_base_url' => 'https://pay.uddoktapay.com',
            'uddoktapay_api_key' => 'live-key-abcdef123456',
        ])->assertOk()->assertJsonPath('settings.uddoktapay_api_key_masked', '****3456');

        $this->assertEquals('live-key-abcdef123456', PlatformSetting::get('uddoktapay_api_key'));
        $this->assertFalse(PlatformSetting::get('uddoktapay_sandbox'));
        $this->assertEquals('https://pay.uddoktapay.com', PlatformSetting::get('uddoktapay_base_url'));
    }

    // ------------------------------------------------------------------
    // POST /api/admin/uddoktapay/test-connection
    // ------------------------------------------------------------------

    public function test_connection_reports_ok_when_gateway_reachable(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('t')->plainTextToken;

        Http::fake([
            '*' => Http::response(['status' => 'ERROR', 'message' => 'not found'], 200),
        ]);

        $this->auth($token)->postJson('/api/admin/uddoktapay/test-connection')
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    public function test_connection_reports_failure_on_401(): void
    {
        $admin = $this->admin();
        $token = $admin->createToken('t')->plainTextToken;

        Http::fake([
            '*' => Http::response('Unauthorized', 401),
        ]);

        $response = $this->auth($token)->postJson('/api/admin/uddoktapay/test-connection')->assertOk();
        $response->assertJson(['ok' => false]);
        $this->assertStringNotContainsString(
            UddoktaPayService::SANDBOX_TEST_KEY,
            $response->getContent()
        );
    }
}
