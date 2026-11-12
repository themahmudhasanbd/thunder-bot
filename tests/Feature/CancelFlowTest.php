<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CancelFlowTest extends TestCase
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

    public function test_end_of_cycle_keeps_access_until_ends_at(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        $plan = Plan::where('slug', 'basic')->firstOrFail();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
            'ends_at' => now()->addDays(10),
        ]);

        $this->auth($token)->postJson('/api/admin/workspaces/'.$ws->id.'/subscription/cancel', [
            'mode' => 'end_of_cycle', 'reason' => 'Too expensive',
        ])->assertOk()
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.cancel_at_period_end', true);

        // Still entitled while the cycle runs.
        $this->assertTrue($sub->fresh()->isActivePeriod());

        // Nightly job flips it to cancelled once ends_at passes.
        $sub->update(['ends_at' => now()->subDay()]);
        $this->artisan('billing:expire-subscriptions')->assertSuccessful();
        $this->assertEquals('cancelled', $sub->fresh()->status);
        $this->assertFalse($sub->fresh()->isActivePeriod());
    }

    public function test_immediate_cancel_revokes_access_at_once(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();
        $plan = Plan::where('slug', 'basic')->firstOrFail();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
            'ends_at' => now()->addDays(10),
        ]);

        $this->auth($token)->postJson('/api/admin/workspaces/'.$ws->id.'/subscription/cancel', [
            'mode' => 'immediate', 'reason' => 'Fraud',
        ])->assertOk()->assertJsonPath('subscription.status', 'cancelled');

        $this->assertFalse($sub->fresh()->isActivePeriod());
    }

    public function test_cancel_requires_mode(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();

        $this->auth($token)->postJson('/api/admin/workspaces/'.$ws->id.'/subscription/cancel', [])
            ->assertStatus(422);
    }

    public function test_cancel_without_subscription_422(): void
    {
        $token = $this->adminToken();
        $ws = $this->workspace();

        $this->auth($token)->postJson('/api/admin/workspaces/'.$ws->id.'/subscription/cancel', [
            'mode' => 'immediate',
        ])->assertStatus(422);
    }
}
