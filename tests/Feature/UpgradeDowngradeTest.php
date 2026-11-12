<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UpgradeDowngradeTest extends TestCase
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

    public function test_upgrade_creates_adj_invoice_for_difference_and_effective_immediately(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        $basic = Plan::where('slug', 'basic')->firstOrFail();
        $pro = Plan::where('slug', 'pro')->firstOrFail();

        Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $basic->id,
            'status' => 'active', 'starts_at' => now()->subDays(5),
            'ends_at' => now()->addDays(25),
        ]);

        $res = $this->auth($token)->postJson(
            '/api/admin/workspaces/'.$ws->id.'/subscription/change-plan',
            ['plan_id' => $pro->id],
        )->assertOk()
            ->assertJsonPath('direction', 'upgrade')
            ->assertJsonPath('plan.name', 'Pro');

        $invoiceNumber = $res->json('invoice.number');
        $this->assertStringEndsWith('-ADJ', $invoiceNumber);

        $invoice = Invoice::where('number', $invoiceNumber)->firstOrFail();
        $this->assertEquals(1000.0, (float) $invoice->amount); // 1499 - 499

        // Effective immediately: current subscription is Pro.
        $this->assertEquals('Pro', $ws->subscription()->with('plan')->first()->plan->name);
    }

    public function test_downgrade_effective_next_cycle_only(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        $basic = Plan::where('slug', 'basic')->firstOrFail();
        $pro = Plan::where('slug', 'pro')->firstOrFail();
        $cycleEnd = now()->addDays(20);

        Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $pro->id,
            'status' => 'active', 'starts_at' => now()->subDays(10),
            'ends_at' => $cycleEnd,
        ]);

        $res = $this->auth($token)->postJson(
            '/api/admin/workspaces/'.$ws->id.'/subscription/change-plan',
            ['plan_id' => $basic->id],
        )->assertOk()
            ->assertJsonPath('direction', 'downgrade');

        // No adjustment invoice for downgrades.
        $this->assertEquals(0, Invoice::where('workspace_id', $ws->id)->count());
        $this->assertNull($res->json('invoice'));

        // Old plan still current until the cycle ends.
        $this->assertEquals('Pro', $ws->subscription()->with('plan')->first()->plan->name);

        // Nightly job rolls the downgrade forward at cycle end.
        $this->travelTo($cycleEnd->copy()->addDay());
        $this->artisan('billing:expire-subscriptions')->assertSuccessful();
        $this->assertEquals('Basic', $ws->fresh()->subscription()->with('plan')->first()->plan->name);
        $this->travelBack();
    }

    public function test_upgrade_from_no_subscription(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        $basic = Plan::where('slug', 'basic')->firstOrFail();

        $this->auth($token)->postJson(
            '/api/admin/workspaces/'.$ws->id.'/subscription/change-plan',
            ['plan_id' => $basic->id],
        )->assertOk()->assertJsonPath('direction', 'upgrade');

        $this->assertEquals('Basic', $ws->subscription()->with('plan')->first()->plan->name);
    }
}
