<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ThunderBot\PaymentReminder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class DunningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Notification::fake();
    }

    private function workspace(): Workspace
    {
        return Workspace::create(['name' => 'Shop', 'slug' => 'ws-'.uniqid()]);
    }

    private function invoice(Workspace $ws, int $daysOverdue): Invoice
    {
        $plan = Plan::where('slug', 'basic')->firstOrFail();
        $sub = Subscription::create([
            'workspace_id' => $ws->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now()->subMonth(),
            'ends_at' => now()->addMonth(),
        ]);
        User::create([
            'name' => 'Client', 'email' => 'c-'.$ws->id.'@example.com', 'password' => 'secret',
            'role' => 'client', 'workspace_id' => $ws->id, 'is_active' => true,
        ]);

        return Invoice::create([
            'number' => 'INV-2026-'.uniqid(), 'workspace_id' => $ws->id,
            'subscription_id' => $sub->id, 'plan_id' => $plan->id,
            'amount' => 499, 'status' => 'issued',
            'due_at' => now()->subDays($daysOverdue), 'issued_at' => now()->subDays($daysOverdue + 3),
        ]);
    }

    public function test_reminder_stage_1_at_7_days(): void
    {
        $inv = $this->invoice($this->workspace(), 8);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $this->assertEquals(1, $inv->fresh()->reminder_stage);
        Notification::assertSentTo(
            User::where('workspace_id', $inv->workspace_id)->where('role', 'client')->first(),
            PaymentReminder::class,
            fn ($n) => $n->stage === 1,
        );
    }

    public function test_reminder_stage_2_at_14_days(): void
    {
        $inv = $this->invoice($this->workspace(), 15);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $this->assertEquals(2, $inv->fresh()->reminder_stage);
    }

    public function test_past_due_at_30_days(): void
    {
        $inv = $this->invoice($this->workspace(), 31);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $this->assertEquals(3, $inv->fresh()->reminder_stage);
        $sub = Subscription::where('workspace_id', $inv->workspace_id)->first();
        $this->assertEquals('past_due', $sub->fresh()->status);
    }

    public function test_expired_at_45_days_unpaid(): void
    {
        $inv = $this->invoice($this->workspace(), 46);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $sub = Subscription::where('workspace_id', $inv->workspace_id)->first();
        $this->assertEquals('expired', $sub->fresh()->status);
    }

    public function test_no_reminder_before_due_plus_7(): void
    {
        $inv = $this->invoice($this->workspace(), 3);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        $this->assertEquals(0, $inv->fresh()->reminder_stage);
        Notification::assertNothingSent();
    }

    public function test_paid_invoices_ignored(): void
    {
        $ws = $this->workspace();
        $inv = $this->invoice($ws, 60);
        $inv->update(['status' => 'paid', 'paid_at' => now()]);

        $this->artisan('billing:expire-subscriptions')->assertSuccessful();

        Notification::assertNothingSent();
        $sub = Subscription::where('workspace_id', $ws->id)->first();
        $this->assertEquals('active', $sub->fresh()->status);
    }
}
