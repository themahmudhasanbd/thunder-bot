<?php

namespace Tests\Feature;

use App\Models\BillingAuditLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SubscriptionExpiryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Notification::fake();
    }

    private function workspace(string $name = 'Shop'): Workspace
    {
        return Workspace::create(['name' => $name, 'slug' => 'ws-'.uniqid()]);
    }

    private function plan(): Plan
    {
        return Plan::where('slug', 'basic')->firstOrFail();
    }

    public function test_trial_past_end_becomes_expired(): void
    {
        $ws = $this->workspace();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $this->plan()->id,
            'status' => 'trial', 'starts_at' => now()->subDays(10),
            'trial_ends_at' => now()->subDay(),
        ]);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $this->assertEquals('expired', $sub->fresh()->status);
        $this->assertDatabaseHas('billing_audit_logs', [
            'workspace_id' => $ws->id, 'action' => 'trial_expired', 'actor_type' => 'system',
        ]);
    }

    public function test_active_past_end_becomes_expired(): void
    {
        $ws = $this->workspace();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $this->plan()->id,
            'status' => 'active', 'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subDay(),
        ]);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $this->assertEquals('expired', $sub->fresh()->status);
        $this->assertDatabaseHas('billing_audit_logs', [
            'workspace_id' => $ws->id, 'action' => 'subscription_expired',
        ]);
    }

    public function test_future_subscriptions_untouched(): void
    {
        $ws = $this->workspace();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $this->plan()->id,
            'status' => 'active', 'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $this->assertEquals('active', $sub->fresh()->status);
    }

    public function test_cancel_at_period_end_becomes_cancelled_not_expired(): void
    {
        $ws = $this->workspace();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $this->plan()->id,
            'status' => 'active', 'starts_at' => now()->subMonth(),
            'ends_at' => now()->subDay(), 'cancel_at_period_end' => true,
        ]);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $this->assertEquals('cancelled', $sub->fresh()->status);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $ws = $this->workspace();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $this->plan()->id,
            'status' => 'active', 'starts_at' => now()->subMonths(2),
            'ends_at' => now()->subDay(),
        ]);

        $this->artisan('billing:expire-subscriptions', ['--dry-run' => true])->assertSuccessful();

        $this->assertEquals('active', $sub->fresh()->status);
        $this->assertDatabaseMissing('billing_audit_logs', ['workspace_id' => $ws->id]);
    }

    public function test_trial_ending_notification_sent_once(): void
    {
        $ws = $this->workspace();
        User::create([
            'name' => 'Client', 'email' => 'c@example.com', 'password' => 'secret',
            'role' => 'client', 'workspace_id' => $ws->id, 'is_active' => true,
        ]);
        Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $this->plan()->id,
            'status' => 'trial', 'starts_at' => now(),
            'trial_ends_at' => now()->addDays(3),
        ]);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();
        Notification::assertSentToTimes(
            User::where('email', 'c@example.com')->first(),
            \App\Notifications\ThunderBot\TrialEnding::class, 1,
        );

        // Second run must not re-notify.
        $this->artisan('billing:expire-subscriptions')->assertSuccessful();
        Notification::assertSentToTimes(
            User::where('email', 'c@example.com')->first(),
            \App\Notifications\ThunderBot\TrialEnding::class, 1,
        );
    }
}
