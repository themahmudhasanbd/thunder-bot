<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Page;
use App\Models\Plan;
use App\Models\ProductSource;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\AiProvider;
use App\Services\ThunderBot\AiResult;
use App\Services\ThunderBot\PlanLimitService;
use App\Services\ThunderBot\ThunderBotBrain;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PlanBillingTest extends TestCase
{
    use RefreshDatabase;

    private function adminToken(): string
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com',
            'password' => 'secret', 'role' => 'admin',
        ]);

        return $user->createToken('t')->plainTextToken;
    }

    private function clientToken(Workspace $workspace): string
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client-'.$workspace->id.'@example.com',
            'password' => 'secret', 'role' => 'client',
            'workspace_id' => $workspace->id,
        ]);

        return $user->createToken('t')->plainTextToken;
    }

    private function auth(string $token)
    {
        return $this->withHeader('Authorization', 'Bearer '.$token);
    }

    private function workspace(string $name = 'Shop'): Workspace
    {
        return Workspace::create(['name' => $name, 'slug' => 'ws-'.uniqid()]);
    }

    private function aiFake(): object
    {
        return new class implements AiProvider
        {
            public array $calls = [];

            public function chat(array $messages, array $tools, array $options = []): AiResult
            {
                $this->calls[] = $messages;

                return new AiResult('hello', [], [], null, 'test-model');
            }
        };
    }

    // ------------------------------------------------------------------
    // Plans (admin)
    // ------------------------------------------------------------------

    public function test_admin_can_crud_plans(): void
    {
        $token = $this->adminToken();

        $created = $this->auth($token)->postJson('/api/admin/plans', [
            'name' => 'Starter',
            'slug' => 'starter',
            'price_monthly' => 299,
            'limits' => ['messages_per_month' => 500, 'max_pages' => 2],
            'sort_order' => 5,
        ])->assertCreated()->json('plan');

        $this->assertSame('starter', $created['slug']);
        $this->assertSame(500, $created['limits']['messages_per_month']);

        $this->auth($token)->getJson('/api/admin/plans')
            ->assertOk()->assertJsonPath('plans.0.slug', 'starter');

        $this->auth($token)->putJson('/api/admin/plans/'.$created['id'], [
            'price_monthly' => 349,
        ])->assertOk()->assertJsonPath('plan.price_monthly', '349.00');

        // Validation: negative price rejected.
        $this->auth($token)->postJson('/api/admin/plans', [
            'name' => 'Bad', 'slug' => 'bad', 'price_monthly' => -5,
        ])->assertStatus(422);

        $this->auth($token)->deleteJson('/api/admin/plans/'.$created['id'])
            ->assertOk()->assertJsonPath('deleted', true);
    }

    public function test_plan_delete_blocked_when_subscriptions_exist(): void
    {
        $this->seed(PlanSeeder::class);
        $token = $this->adminToken();
        $workspace = $this->workspace();

        $plan = Plan::where('slug', 'basic')->first();
        Subscription::create([
            'workspace_id' => $workspace->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
        ]);

        $this->auth($token)->deleteJson('/api/admin/plans/'.$plan->id)->assertStatus(422);
    }

    public function test_client_cannot_access_plan_admin(): void
    {
        $workspace = $this->workspace();
        $token = $this->clientToken($workspace);

        $this->auth($token)->getJson('/api/admin/plans')->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Subscriptions (admin)
    // ------------------------------------------------------------------

    public function test_admin_can_assign_and_list_subscriptions(): void
    {
        $this->seed(PlanSeeder::class);
        $token = $this->adminToken();
        $workspace = $this->workspace();

        $plan = Plan::where('slug', 'pro')->first();

        $this->auth($token)->putJson("/api/admin/workspaces/{$workspace->id}/subscription", [
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->toDateTimeString(),
            'ends_at' => now()->addMonth()->toDateTimeString(),
            'notes' => 'Paid via bKash TrxID ABC123',
        ])->assertCreated()->assertJsonPath('plan.slug', 'pro');

        $this->assertSame('pro', $workspace->fresh()->subscription->plan->slug);

        // List with status filter.
        $this->auth($token)->getJson('/api/admin/subscriptions?status=active')
            ->assertOk()->assertJsonPath('subscriptions.0.status', 'active');

        $this->auth($token)->getJson('/api/admin/subscriptions?status=trial')
            ->assertOk()->assertJsonCount(0, 'subscriptions');

        // Second assignment keeps history (latest wins).
        $basic = Plan::where('slug', 'basic')->first();
        $this->auth($token)->putJson("/api/admin/workspaces/{$workspace->id}/subscription", [
            'plan_id' => $basic->id, 'status' => 'active',
        ])->assertCreated();
        $this->assertSame('basic', $workspace->fresh()->subscription->plan->slug);
        $this->assertSame(2, Subscription::where('workspace_id', $workspace->id)->count());
    }

    public function test_admin_workspace_usage_shape(): void
    {
        $this->seed(PlanSeeder::class);
        $token = $this->adminToken();
        $workspace = $this->workspace();

        $this->auth($token)->getJson("/api/admin/workspaces/{$workspace->id}/usage")
            ->assertOk()
            ->assertJsonStructure([
                'plan' => ['id', 'name', 'slug', 'price_monthly'],
                'usage' => [['metric', 'label', 'used', 'limit', 'unit']],
                'over_limit',
            ])
            ->assertJsonPath('plan.slug', 'free')
            ->assertJsonPath('subscription', null)
            ->assertJsonPath('over_limit', false);
    }

    // ------------------------------------------------------------------
    // Limits
    // ------------------------------------------------------------------

    public function test_ai_blocked_when_over_message_limit(): void
    {
        $this->seed(PlanSeeder::class);
        $workspace = $this->workspace();

        $plan = Plan::create([
            'name' => 'Tiny', 'slug' => 'tiny', 'price_monthly' => 0,
            'limits' => ['messages_per_month' => 1, 'ai_tokens_per_month' => 1000000],
            'is_active' => true,
        ]);
        Subscription::create([
            'workspace_id' => $workspace->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
        ]);

        $service = new PlanLimitService;
        $this->assertTrue($service->aiAllowed($workspace));

        $page = Page::create(['workspace_id' => $workspace->id, 'page_id' => 'p1', 'name' => 'P']);
        $conv = Conversation::create(['page_id' => $page->id, 'psid' => 'u1', 'status' => 'bot']);
        Message::create(['conversation_id' => $conv->id, 'direction' => 'out', 'body' => 'hi']);

        $check = $service->check($workspace, 'messages_per_month');
        $this->assertFalse($check['allowed']);
        $this->assertSame(1, $check['used']);
        $this->assertSame(1, $check['limit']);
        $this->assertFalse($service->aiAllowed($workspace));
    }

    public function test_subscription_period_gates_ai(): void
    {
        $this->seed(PlanSeeder::class);
        $workspace = $this->workspace();

        $plan = Plan::where('slug', 'pro')->first();
        Subscription::create([
            'workspace_id' => $workspace->id, 'plan_id' => $plan->id,
            'status' => 'expired', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subDay(),
        ]);

        $this->assertFalse((new PlanLimitService)->aiAllowed($workspace));

        // Cancelled is also not entitled.
        $workspace->subscriptions()->delete();
        Subscription::create([
            'workspace_id' => $workspace->id, 'plan_id' => $plan->id,
            'status' => 'cancelled', 'starts_at' => now(),
        ]);
        $this->assertFalse($workspace->fresh()->subscription->isActivePeriod());
        $this->assertFalse((new PlanLimitService)->aiAllowed($workspace->fresh()));
    }

    public function test_reply_sends_nothing_when_plan_blocks(): void
    {
        $this->seed(PlanSeeder::class);
        $workspace = $this->workspace();

        $plan = Plan::create([
            'name' => 'Tiny', 'slug' => 'tiny', 'price_monthly' => 0,
            'limits' => ['messages_per_month' => 0, 'ai_tokens_per_month' => 1000000],
            'is_active' => true,
        ]);
        Subscription::create([
            'workspace_id' => $workspace->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
        ]);

        $page = Page::create(['workspace_id' => $workspace->id, 'page_id' => 'p1', 'name' => 'P']);
        $conv = Conversation::create(['page_id' => $page->id, 'psid' => 'u1', 'status' => 'bot']);

        $fake = $this->aiFake();
        $brain = new ThunderBotBrain($fake);
        $brain->reply($conv, 'hello');

        $this->assertCount(0, $fake->calls, 'AI provider must not be called when plan blocks');
        $this->assertSame(0, Message::where('direction', 'out')->count());
    }

    public function test_product_creation_422_when_over_product_limit(): void
    {
        $this->seed(PlanSeeder::class);
        $workspace = $this->workspace();
        $token = $this->clientToken($workspace);

        $plan = Plan::create([
            'name' => 'Tiny', 'slug' => 'tiny', 'price_monthly' => 0,
            'limits' => ['max_products' => 1], 'is_active' => true,
        ]);
        Subscription::create([
            'workspace_id' => $workspace->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
        ]);

        ProductSource::create([
            'workspace_id' => $workspace->id, 'name' => 'Catalog', 'type' => 'manual',
            'config' => ['catalog' => [['id' => 'p1', 'name' => 'Item One', 'price' => 100]]],
        ]);

        // Replacing the catalog with 2 items exceeds the limit of 1.
        $this->auth($token)->putJson('/api/client/product-source', [
            'config' => ['catalog' => [
                ['name' => 'Item One', 'price' => 100],
                ['name' => 'Item Two', 'price' => 200],
            ]],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'plan_limit_exceeded')
            ->assertJsonPath('metric', 'max_products');

        // Within the limit passes.
        $this->auth($token)->putJson('/api/client/product-source', [
            'config' => ['catalog' => [['name' => 'Item One', 'price' => 100]]],
        ])->assertOk();
    }

    public function test_page_connect_422_when_over_page_limit(): void
    {
        $this->seed(PlanSeeder::class);
        $workspace = $this->workspace();
        $token = $this->clientToken($workspace);

        $plan = Plan::create([
            'name' => 'Tiny', 'slug' => 'tiny', 'price_monthly' => 0,
            'limits' => ['max_pages' => 1], 'is_active' => true,
        ]);
        Subscription::create([
            'workspace_id' => $workspace->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
        ]);

        Page::create(['workspace_id' => $workspace->id, 'page_id' => 'existing', 'name' => 'E']);

        Cache::put('tb_connect:tok123', [
            'workspace_id' => $workspace->id,
            'user_token' => 'ut',
            'pages' => [['page_id' => 'newpage', 'name' => 'New Page']],
        ], now()->addMinutes(5));

        $this->auth($token)->postJson('/api/client/pages', [
            'page_id' => 'newpage',
            'connect_token' => 'tok123',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'plan_limit_exceeded')
            ->assertJsonPath('metric', 'max_pages');

        $this->assertFalse(Page::where('page_id', 'newpage')->exists());
    }

    // ------------------------------------------------------------------
    // Client billing + isolation
    // ------------------------------------------------------------------

    public function test_no_plans_seeded_means_unlimited_not_404(): void
    {
        // Degenerate case: plans table empty (seeder not run yet).
        // Billing must fail open — never 404 the product.
        $workspace = $this->workspace('No Plans Shop');

        $this->auth($this->clientToken($workspace))->getJson('/api/client/billing')
            ->assertOk()
            ->assertJsonPath('plan', null)
            ->assertJsonPath('over_limit', false);

        $this->assertTrue(
            app(\App\Services\ThunderBot\PlanLimitService::class)->aiAllowed($workspace)
        );
    }

    public function test_client_billing_shape_and_isolation(): void
    {
        $this->seed(PlanSeeder::class);
        $workspaceA = $this->workspace('Shop A');
        $workspaceB = $this->workspace('Shop B');

        $pro = Plan::where('slug', 'pro')->first();
        Subscription::create([
            'workspace_id' => $workspaceB->id, 'plan_id' => $pro->id,
            'status' => 'active', 'starts_at' => now(),
        ]);

        $this->auth($this->clientToken($workspaceA))->getJson('/api/client/billing')
            ->assertOk()
            ->assertJsonStructure([
                'plan' => ['id', 'name', 'slug', 'price_monthly'],
                'usage' => [['metric', 'label', 'used', 'limit', 'unit']],
                'over_limit',
            ])
            // A has no subscription → Free plan fallback, not B's Pro.
            ->assertJsonPath('plan.slug', 'free')
            ->assertJsonPath('subscription', null);

        // Sanctum's RequestGuard caches the authenticated user for the life of
        // the test's application instance; clear it so the second token
        // re-authenticates as the other user.
        $this->app['auth']->forgetGuards();

        $this->auth($this->clientToken($workspaceB))->getJson('/api/client/billing')
            ->assertOk()
            ->assertJsonPath('plan.slug', 'pro')
            ->assertJsonPath('subscription.status', 'active');
    }

    public function test_snapshot_warns_at_80_percent_and_critical_at_100(): void
    {
        $this->seed(PlanSeeder::class);
        $workspace = $this->workspace();

        $plan = Plan::create([
            'name' => 'Metered', 'slug' => 'metered', 'price_monthly' => 0,
            'limits' => ['messages_per_month' => 10, 'ai_tokens_per_month' => 1000000],
            'is_active' => true,
        ]);
        Subscription::create([
            'workspace_id' => $workspace->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now(),
        ]);

        $page = Page::create(['workspace_id' => $workspace->id, 'page_id' => 'p1', 'name' => 'P']);
        $conv = Conversation::create(['page_id' => $page->id, 'psid' => 'u1', 'status' => 'bot']);

        $service = new PlanLimitService;

        // 8 of 10 = 80% → warning, not critical.
        for ($i = 0; $i < 8; $i++) {
            Message::create(['conversation_id' => $conv->id, 'direction' => 'out', 'body' => 'hi']);
        }
        $row = collect($service->snapshot($workspace)['usage'])
            ->firstWhere('metric', 'messages_per_month');
        $this->assertSame(80, $row['pct']);
        $this->assertTrue($row['warning']);
        $this->assertFalse($row['critical']);
        $this->assertFalse($service->snapshot($workspace)['over_limit']);

        // 10 of 10 = 100% → critical.
        for ($i = 0; $i < 2; $i++) {
            Message::create(['conversation_id' => $conv->id, 'direction' => 'out', 'body' => 'hi']);
        }
        $snapshot = $service->snapshot($workspace);
        $row = collect($snapshot['usage'])->firstWhere('metric', 'messages_per_month');
        $this->assertSame(100, $row['pct']);
        $this->assertFalse($row['warning']);
        $this->assertTrue($row['critical']);
        $this->assertTrue($snapshot['over_limit']);
        $this->assertSame(80, $snapshot['warn_at_pct']);

        // Unlimited metric → pct null, no flags.
        $row = collect($snapshot['usage'])->firstWhere('metric', 'max_products');
        $this->assertNull($row['pct']);
        $this->assertFalse($row['warning']);
        $this->assertFalse($row['critical']);
    }
}
