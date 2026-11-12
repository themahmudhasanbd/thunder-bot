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

class BillingAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Notification::fake();
    }

    private function adminToken(): string
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret', 'role' => 'admin', 'is_active' => true,
        ]);

        return $user->createToken('t')->plainTextToken;
    }

    private function workspace(): Workspace
    {
        return Workspace::create(['name' => 'Shop', 'slug' => 'ws-'.uniqid()]);
    }

    private function auth(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    public function test_upsert_writes_audit_with_before_after_and_actor(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        $basic = Plan::where('slug', 'basic')->firstOrFail();
        $pro = Plan::where('slug', 'pro')->firstOrFail();

        // First assignment: no "before".
        $this->auth($token)->putJson('/api/admin/workspaces/'.$ws->id.'/subscription', [
            'plan_id' => $basic->id, 'status' => 'active',
            'starts_at' => now()->toDateTimeString(),
            'ends_at' => now()->addMonth()->toDateTimeString(),
        ])->assertCreated();

        // Second assignment: before/after must be captured.
        $this->auth($token)->putJson('/api/admin/workspaces/'.$ws->id.'/subscription', [
            'plan_id' => $pro->id, 'status' => 'active',
            'starts_at' => now()->toDateTimeString(),
            'ends_at' => now()->addMonth()->toDateTimeString(),
        ])->assertCreated();

        $log = \App\Models\BillingAuditLog::where('workspace_id', $ws->id)
            ->where('action', 'subscription_assigned')
            ->get()
            ->firstWhere(fn ($l) => $l->before !== null);

        $this->assertNotNull($log);
        $this->assertEquals('Basic', $log->before['plan']);
        $this->assertEquals($pro->id, $log->after['plan_id']);
        $this->assertNotNull($log->actor_id);
        $this->assertEquals('admin', $log->actor_type);
    }

    public function test_upsert_supersedes_old_rows(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        $basic = Plan::where('slug', 'basic')->firstOrFail();
        $pro = Plan::where('slug', 'pro')->firstOrFail();

        $this->auth($token)->putJson('/api/admin/workspaces/'.$ws->id.'/subscription', [
            'plan_id' => $basic->id, 'status' => 'active', 'starts_at' => now()->toDateTimeString(),
        ])->assertCreated();
        $this->auth($token)->putJson('/api/admin/workspaces/'.$ws->id.'/subscription', [
            'plan_id' => $pro->id, 'status' => 'active', 'starts_at' => now()->toDateTimeString(),
        ])->assertCreated();

        // Only one current subscription; the old one superseded, not deleted.
        $this->assertEquals(2, Subscription::where('workspace_id', $ws->id)->count());
        $this->assertEquals(1, Subscription::where('workspace_id', $ws->id)->whereNull('superseded_at')->count());
        $this->assertEquals('Pro', $ws->subscription()->with('plan')->first()->plan->name);
    }

    public function test_cancel_writes_audit(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        $plan = Plan::where('slug', 'basic')->firstOrFail();
        Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(), 'ends_at' => now()->addMonth(),
        ]);

        $this->auth($token)->postJson('/api/admin/workspaces/'.$ws->id.'/subscription/cancel', [
            'mode' => 'immediate', 'reason' => 'Customer requested',
        ])->assertOk()->assertJsonPath('subscription.status', 'cancelled');

        $this->assertDatabaseHas('billing_audit_logs', [
            'workspace_id' => $ws->id, 'action' => 'subscription_cancelled',
        ]);
    }

    public function test_verify_writes_audit_with_actor(): void
    {
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret', 'role' => 'admin', 'is_active' => true,
        ]);
        $token = $admin->createToken('t')->plainTextToken;
        $ws = $this->workspace();
        $plan = Plan::where('slug', 'basic')->firstOrFail();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
        ]);
        $invoice = Invoice::create([
            'number' => 'INV-2026-AUD1', 'workspace_id' => $ws->id,
            'subscription_id' => $sub->id, 'plan_id' => $plan->id,
            'amount' => 499, 'status' => 'issued',
            'due_at' => now()->addDays(3), 'issued_at' => now(),
        ]);
        $payment = SubscriptionPayment::create([
            'workspace_id' => $ws->id, 'invoice_id' => $invoice->id,
            'method' => 'bkash', 'trx_id' => 'AUDIT01',
            'amount' => 499, 'paid_at' => now(), 'status' => 'pending',
        ]);

        $this->auth($token)->postJson('/api/admin/payment-claims/'.$payment->id.'/verify')->assertOk();

        $log = \App\Models\BillingAuditLog::where('workspace_id', $ws->id)
            ->where('action', 'payment_verified')->first();
        $this->assertNotNull($log);
        $this->assertEquals($admin->id, $log->actor_id);
        $this->assertEquals('AUDIT01', $log->after['trx_id']);
    }

    public function test_audit_list_endpoint(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        \App\Models\BillingAuditLog::log($ws->id, 'test_action', ['a' => 1], ['b' => 2]);

        $this->auth($token)->getJson('/api/admin/billing/audit?workspace_id='.$ws->id)
            ->assertOk()
            ->assertJsonPath('logs.0.action', 'test_action')
            ->assertJsonPath('logs.0.before.a', 1);
    }
}
