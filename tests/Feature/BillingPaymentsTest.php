<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class BillingPaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret', 'role' => 'admin', 'is_active' => true,
        ]);
    }

    private function adminToken(): string
    {
        return $this->admin()->createToken('t')->plainTextToken;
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

    private function activeSubscription(Workspace $ws): Subscription
    {
        return Subscription::create([
            'workspace_id' => $ws->id,
            'plan_id' => $this->basicPlan()->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);
    }

    public function test_duplicate_trx_id_rejected_with_409(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        $sub = $this->activeSubscription($ws);
        $token = $this->clientToken($ws);

        $invoice = Invoice::create([
            'number' => 'INV-2026-0001', 'workspace_id' => $ws->id,
            'subscription_id' => $sub->id, 'plan_id' => $this->basicPlan()->id,
            'amount' => 499, 'status' => 'issued',
            'due_at' => now()->addDays(3), 'issued_at' => now(),
        ]);

        $payload = [
            'invoice_id' => $invoice->id, 'method' => 'bkash',
            'trx_id' => 'ABC123XYZ9', 'sender_msisdn' => '01700000000',
            'amount' => 499,
        ];

        $this->auth($token)->postJson('/api/client/payment-claims', $payload)->assertCreated();

        // Same TrxID again — even from another workspace — must 409.
        $ws2 = $this->workspace('Other');
        $sub2 = Subscription::create([
            'workspace_id' => $ws2->id, 'plan_id' => $this->basicPlan()->id,
            'status' => 'active', 'starts_at' => now(),
        ]);
        $inv2 = Invoice::create([
            'number' => 'INV-2026-0002', 'workspace_id' => $ws2->id,
            'subscription_id' => $sub2->id, 'plan_id' => $this->basicPlan()->id,
            'amount' => 499, 'status' => 'issued',
            'due_at' => now()->addDays(3), 'issued_at' => now(),
        ]);
        $token2 = $this->clientToken($ws2);

        $this->auth($token2)->postJson('/api/client/payment-claims', array_merge($payload, [
            'invoice_id' => $inv2->id,
        ]))->assertStatus(409)->assertJson(['code' => 'duplicate_trx_id']);
    }

    public function test_verify_flow_activates_subscription_issues_receipt_marks_invoice_paid(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        $sub = $this->activeSubscription($ws);
        $adminToken = $this->adminToken();

        $invoice = Invoice::create([
            'number' => 'INV-2026-0001', 'workspace_id' => $ws->id,
            'subscription_id' => $sub->id, 'plan_id' => $this->basicPlan()->id,
            'period_start' => now(), 'period_end' => now()->addMonth(),
            'amount' => 499, 'status' => 'issued',
            'due_at' => now()->addDays(3), 'issued_at' => now(),
        ]);

        $payment = SubscriptionPayment::create([
            'workspace_id' => $ws->id, 'subscription_id' => $sub->id,
            'invoice_id' => $invoice->id, 'method' => 'bkash',
            'trx_id' => 'VERIFYME01', 'sender_msisdn' => '01700000000',
            'amount' => 499, 'paid_at' => now(), 'status' => 'pending',
        ]);

        $res = $this->auth($adminToken)
            ->postJson('/api/admin/payment-claims/'.$payment->id.'/verify')
            ->assertOk();

        $res->assertJsonPath('payment.status', 'verified');
        $this->assertNotEmpty($res->json('receipt.number'));
        $this->assertStringStartsWith('REC-', $res->json('receipt.number'));

        $this->assertEquals('paid', $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->paid_at);
        $this->assertEquals('verified', $payment->fresh()->status);
        $this->assertDatabaseHas('receipts', ['payment_id' => $payment->id]);

        // Double-verify must fail, not double-issue.
        $this->auth($adminToken)
            ->postJson('/api/admin/payment-claims/'.$payment->id.'/verify')
            ->assertStatus(422);
        $this->assertEquals(1, \App\Models\Receipt::where('payment_id', $payment->id)->count());
    }

    public function test_reject_keeps_subscription_unchanged(): void
    {
        Notification::fake();
        $ws = $this->workspace();
        $sub = $this->activeSubscription($ws);
        $adminToken = $this->adminToken();

        $invoice = Invoice::create([
            'number' => 'INV-2026-0001', 'workspace_id' => $ws->id,
            'subscription_id' => $sub->id, 'plan_id' => $this->basicPlan()->id,
            'amount' => 499, 'status' => 'issued',
            'due_at' => now()->addDays(3), 'issued_at' => now(),
        ]);

        $payment = SubscriptionPayment::create([
            'workspace_id' => $ws->id, 'invoice_id' => $invoice->id,
            'method' => 'bkash', 'trx_id' => 'REJECTME01',
            'amount' => 499, 'paid_at' => now(), 'status' => 'pending',
        ]);

        $this->auth($adminToken)
            ->postJson('/api/admin/payment-claims/'.$payment->id.'/reject', ['reason' => 'TrxID not found'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'rejected');

        $this->assertEquals('issued', $invoice->fresh()->status);
        $this->assertEquals('active', $sub->fresh()->status);
        $this->assertDatabaseMissing('receipts', ['payment_id' => $payment->id]);
    }

    public function test_client_cannot_verify_claim(): void
    {
        $ws = $this->workspace();
        $token = $this->clientToken($ws);

        $payment = SubscriptionPayment::create([
            'workspace_id' => $ws->id, 'method' => 'bkash',
            'trx_id' => 'CLIENTV01', 'amount' => 499,
            'paid_at' => now(), 'status' => 'pending',
        ]);

        $this->auth($token)
            ->postJson('/api/admin/payment-claims/'.$payment->id.'/verify')
            ->assertForbidden();
    }

    public function test_invoice_numbers_sequential_and_unique(): void
    {
        $adminToken = $this->adminToken();
        $ws = $this->workspace();
        $plan = $this->basicPlan();

        $numbers = [];
        for ($i = 0; $i < 3; $i++) {
            $res = $this->auth($adminToken)->postJson('/api/admin/invoices', [
                'workspace_id' => $ws->id,
                'plan_id' => $plan->id,
                'amount' => 499,
            ])->assertCreated();
            $numbers[] = $res->json('invoice.number');
        }

        $this->assertCount(3, array_unique($numbers));
        $seqs = array_map(fn ($n) => (int) substr($n, -4), $numbers);
        $this->assertEquals([$seqs[0], $seqs[0] + 1, $seqs[0] + 2], $seqs);
        $this->assertStringStartsWith('INV-'.now()->year.'-', $numbers[0]);
    }

    public function test_claim_validates_trx_id_format(): void
    {
        $ws = $this->workspace();
        $token = $this->clientToken($ws);

        $this->auth($token)->postJson('/api/client/payment-claims', [
            'invoice_id' => (string) \Illuminate\Support\Str::uuid(),
            'method' => 'bkash',
            'trx_id' => 'ab', // too short
            'amount' => 499,
        ])->assertStatus(422);
    }
}
