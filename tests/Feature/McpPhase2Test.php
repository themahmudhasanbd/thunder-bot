<?php

namespace Tests\Feature;

use App\Jobs\ProcessBroadcast;
use App\Models\Broadcast;
use App\Models\Conversation;
use App\Models\Coupon;
use App\Models\McpToolCall;
use App\Models\Order;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\UnansweredQuestion;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * MCP Phase 2 (write tools): mcp:write gating, tool behavior, validation,
 * workspace isolation, daily budget, write throttle, PII redaction and the
 * admin token-budget endpoint.
 */
class McpPhase2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    // ------------------------------------------------------------------
    // Helpers (mirrors McpServerTest)
    // ------------------------------------------------------------------

    private function workspace(string $name = 'Shop'): Workspace
    {
        return Workspace::create(['name' => $name, 'slug' => 'ws-'.uniqid()]);
    }

    private function client(Workspace $ws, array $abilities = ['mcp:read', 'mcp:write']): array
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client-'.uniqid().'@example.com',
            'password' => 'secret', 'role' => 'client',
            'workspace_id' => $ws->id, 'is_active' => true,
        ]);

        return [$user, $user->createToken('mcp-test', $abilities)->plainTextToken];
    }

    private function admin(): array
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin-'.uniqid().'@example.com',
            'password' => 'secret', 'role' => 'admin', 'is_active' => true,
        ]);

        return [$user, $user->createToken('mcp-admin', ['*'])->plainTextToken];
    }

    private function mcp(?string $token, string $method, array $params = [], $id = 1)
    {
        // The auth manager (and its cached guards) persists across postJson
        // calls within one test — without this, a second Bearer token would
        // silently resolve to the first request's user.
        $this->app['auth']->forgetGuards();

        $t = $this;
        if ($token) {
            $t = $this->withHeader('Authorization', 'Bearer '.$token);
        }

        return $t->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params,
        ]);
    }

    private function callTool(string $token, string $tool, array $args = []): array
    {
        $res = $this->mcp($token, 'tools/call', ['name' => $tool, 'arguments' => $args]);

        return [$res, $res->json()];
    }

    private function seedCatalog(Workspace $ws): void
    {
        ProductSource::create([
            'workspace_id' => $ws->id,
            'type' => 'manual',
            'name' => 'Catalog',
            'config' => ['catalog' => [
                ['id' => 'p1', 'name' => 'Demo Backpack', 'price' => 1499, 'category' => 'Bags', 'stock' => 5],
                ['id' => 'p2', 'name' => 'Demo Mug', 'price' => 349, 'category' => 'Home', 'stock' => 10],
            ]],
        ]);
    }

    private function seedPage(Workspace $ws, bool $botEnabled = true): Page
    {
        return Page::create([
            'workspace_id' => $ws->id,
            'page_id' => '9'.random_int(10000000000000, 99999999999999),
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake'),
            'webhook_subscribed' => true,
            'bot_enabled' => $botEnabled,
        ]);
    }

    private function seedOrder(Workspace $ws, array $over = []): Order
    {
        return Order::create(array_merge([
            'workspace_id' => $ws->id, 'customer_name' => 'Rahim',
            'customer_phone' => '01712345678', 'customer_address' => 'House 12, Dhaka',
            'items' => [['name' => 'Bag', 'price' => 1000, 'qty' => 1]],
            'total' => 1000, 'status' => 'pending',
        ], $over));
    }

    // ------------------------------------------------------------------
    // Write gating
    // ------------------------------------------------------------------

    public function test_write_tool_with_read_only_token_gets_403(): void
    {
        [$user, $token] = $this->client($this->workspace(), ['mcp:read']);

        [$res, $json] = $this->callTool($token, 'create_coupon', [
            'code' => 'EID20', 'type' => 'percent', 'value' => 10,
        ]);

        $res->assertOk();
        $this->assertSame(-32003, $json['error']['code']);
        $this->assertSame(403, $json['error']['data']['rest_code']);
        $this->assertSame('mcp_write_required', $json['error']['data']['code']);
        $this->assertSame(0, Coupon::count());
    }

    public function test_read_tools_still_work_with_read_only_token(): void
    {
        [$user, $token] = $this->client($this->workspace(), ['mcp:read']);

        [$res, $json] = $this->callTool($token, 'thunderbot_help');

        $res->assertOk();
        $this->assertFalse($json['result']['structuredContent']['write_enabled']);
    }

    public function test_wildcard_token_can_use_write_tools(): void
    {
        [$user, $token] = $this->client($this->workspace(), ['*']);

        [$res, $json] = $this->callTool($token, 'create_coupon', [
            'code' => 'WILD10', 'type' => 'percent', 'value' => 10,
        ]);

        $res->assertOk();
        $this->assertSame('WILD10', $json['result']['structuredContent']['coupon']['code']);
    }

    public function test_help_reflects_write_ability(): void
    {
        [$u1, $writeToken] = $this->client($this->workspace(), ['mcp:read', 'mcp:write']);
        [$u2, $readToken] = $this->client($this->workspace(), ['mcp:read']);

        [, $j1] = $this->callTool($writeToken, 'thunderbot_help');
        [, $j2] = $this->callTool($readToken, 'thunderbot_help');

        $this->assertTrue($j1['result']['structuredContent']['write_enabled']);
        $this->assertFalse($j2['result']['structuredContent']['write_enabled']);
    }

    public function test_tools_list_includes_write_tools(): void
    {
        [$user, $token] = $this->client($this->workspace());

        $res = $this->mcp($token, 'tools/list');

        $res->assertOk();
        $names = array_column($res->json('result.tools'), 'name');
        foreach (['create_coupon', 'update_coupon', 'create_broadcast', 'update_product',
                  'reply_to_conversation', 'resolve_handoff', 'update_order_status', 'promote_faq'] as $expected) {
            $this->assertContains($expected, $names);
        }
        $this->assertCount(19, $names);
    }

    // ------------------------------------------------------------------
    // Coupons
    // ------------------------------------------------------------------

    public function test_create_coupon_uppercases_code(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'create_coupon', [
            'code' => 'eid20', 'type' => 'percent', 'value' => 10,
        ]);

        $res->assertOk();
        $coupon = $json['result']['structuredContent']['coupon'];
        $this->assertSame('EID20', $coupon['code']);
        $this->assertSame($user->workspace_id, $coupon['workspace_id']);
    }

    public function test_create_coupon_rejects_duplicate_code(): void
    {
        [$user, $token] = $this->client($this->workspace());

        $this->callTool($token, 'create_coupon', ['code' => 'DUP', 'type' => 'fixed', 'value' => 50]);
        [$res, $json] = $this->callTool($token, 'create_coupon', ['code' => 'dup', 'type' => 'fixed', 'value' => 60]);

        $res->assertOk();
        $this->assertSame(-32602, $json['error']['code']);
        $this->assertSame('duplicate_coupon_code', $json['error']['data']['code']);
    }

    public function test_create_coupon_rejects_percent_over_100(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'create_coupon', [
            'code' => 'BIG', 'type' => 'percent', 'value' => 150,
        ]);

        $res->assertOk();
        $this->assertSame(-32602, $json['error']['code']);
    }

    public function test_create_coupon_validation(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'create_coupon', ['code' => 'X']);

        $res->assertOk();
        $this->assertSame(-32602, $json['error']['code']);
        $this->assertSame(422, $json['error']['data']['rest_code']);
    }

    public function test_update_coupon_toggles_active(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        $coupon = Coupon::create(['workspace_id' => $ws->id, 'code' => 'T1', 'type' => 'percent', 'value' => 5, 'is_active' => true]);

        [$res, $json] = $this->callTool($token, 'update_coupon', [
            'coupon_id' => $coupon->id, 'is_active' => false,
        ]);

        $res->assertOk();
        $this->assertFalse((bool) $json['result']['structuredContent']['coupon']['is_active']);
    }

    public function test_update_coupon_not_found(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'update_coupon', [
            'coupon_id' => '00000000-0000-0000-0000-000000000000', 'is_active' => false,
        ]);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);
    }

    public function test_update_coupon_cross_workspace_not_found(): void
    {
        $wsA = $this->workspace('A');
        $wsB = $this->workspace('B');
        [$user, $token] = $this->client($wsA);
        $coupon = Coupon::create(['workspace_id' => $wsB->id, 'code' => 'B1', 'type' => 'percent', 'value' => 5]);

        [$res, $json] = $this->callTool($token, 'update_coupon', [
            'coupon_id' => $coupon->id, 'is_active' => false,
        ]);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);
        $this->assertTrue($coupon->fresh()->is_active);
    }

    // ------------------------------------------------------------------
    // Broadcasts
    // ------------------------------------------------------------------

    public function test_create_broadcast_schedules_and_previews(): void
    {
        Queue::fake();
        $ws = $this->workspace();
        $page = $this->seedPage($ws);
        [$user, $token] = $this->client($ws);

        [$res, $json] = $this->callTool($token, 'create_broadcast', [
            'name' => 'Eid sale',
            'page_id' => $page->id,
            'segment' => 'all',
            'message' => 'Eid Mubarak! 20% off today.',
            'scheduled_at' => now()->addHour()->toDateTimeString(),
        ]);

        $res->assertOk();
        $out = $json['result']['structuredContent'];
        $this->assertSame('scheduled', $out['broadcast']['status']);
        $this->assertArrayHasKey('reachable_count', $out);
        Queue::assertPushed(ProcessBroadcast::class);
        $this->assertSame(1, Broadcast::count());
    }

    public function test_create_broadcast_requires_future_scheduled_at(): void
    {
        $ws = $this->workspace();
        $page = $this->seedPage($ws);
        [$user, $token] = $this->client($ws);

        $base = ['name' => 'X', 'page_id' => $page->id, 'segment' => 'all', 'message' => 'Hi'];

        [$res, $json] = $this->callTool($token, 'create_broadcast', $base);
        $this->assertSame(-32602, $json['error']['code']);

        [$res2, $json2] = $this->callTool($token, 'create_broadcast', $base + [
            'scheduled_at' => now()->subHour()->toDateTimeString(),
        ]);
        $this->assertSame(-32602, $json2['error']['code']);
        $this->assertSame(0, Broadcast::count());
    }

    public function test_create_broadcast_rejects_disabled_page(): void
    {
        $ws = $this->workspace();
        $page = $this->seedPage($ws, false);
        [$user, $token] = $this->client($ws);

        [$res, $json] = $this->callTool($token, 'create_broadcast', [
            'name' => 'X', 'page_id' => $page->id, 'segment' => 'all',
            'message' => 'Hi', 'scheduled_at' => now()->addHour()->toDateTimeString(),
        ]);

        $res->assertOk();
        $this->assertSame(-32602, $json['error']['code']);
        $this->assertSame('bot_disabled', $json['error']['data']['code']);
    }

    // ------------------------------------------------------------------
    // Products
    // ------------------------------------------------------------------

    public function test_update_product_patches_price(): void
    {
        $ws = $this->workspace();
        $this->seedCatalog($ws);
        [$user, $token] = $this->client($ws);

        [$res, $json] = $this->callTool($token, 'update_product', [
            'product_id' => 'p1', 'price' => 1299,
        ]);

        $res->assertOk();
        $product = $json['result']['structuredContent']['product'];
        // assertEquals: JSON may decode 1299 as int or float
        $this->assertEquals(1299, $product['price']);
        $this->assertSame('Demo Backpack', $product['name']);
        $this->assertSame('Bags', $product['category']);

        $catalog = ProductSource::where('workspace_id', $ws->id)->first()->config['catalog'];
        $this->assertEquals(1299, collect($catalog)->firstWhere('id', 'p1')['price']);
    }

    public function test_update_product_not_found(): void
    {
        $ws = $this->workspace();
        $this->seedCatalog($ws);
        [$user, $token] = $this->client($ws);

        [$res, $json] = $this->callTool($token, 'update_product', [
            'product_id' => 'nope', 'price' => 10,
        ]);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);
    }

    public function test_update_product_cross_workspace_not_found(): void
    {
        $wsA = $this->workspace('A');
        $wsB = $this->workspace('B');
        $this->seedCatalog($wsB);
        [$user, $token] = $this->client($wsA);

        [$res, $json] = $this->callTool($token, 'update_product', [
            'product_id' => 'p1', 'price' => 10,
        ]);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);
    }

    // ------------------------------------------------------------------
    // Conversations
    // ------------------------------------------------------------------

    public function test_reply_to_conversation_sends(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['recipient_id' => '1', 'message_id' => 'mid.1'], 200)]);

        $ws = $this->workspace();
        $page = $this->seedPage($ws);
        [$user, $token] = $this->client($ws);
        $convo = Conversation::create([
            'page_id' => $page->id, 'psid' => '424242', 'status' => 'bot',
            'last_message_at' => now(),
        ]);

        [$res, $json] = $this->callTool($token, 'reply_to_conversation', [
            'conversation_id' => $convo->id, 'message' => 'Hello from the store!',
        ]);

        $res->assertOk();
        $out = $json['result']['structuredContent'];
        $this->assertTrue($out['sent']);
        $this->assertSame(1, $convo->messages()->where('direction', 'out')->count());
    }

    public function test_reply_to_conversation_suppressed_when_opted_out(): void
    {
        $ws = $this->workspace();
        $page = $this->seedPage($ws);
        [$user, $token] = $this->client($ws);
        $convo = Conversation::create([
            'page_id' => $page->id, 'psid' => '424242', 'status' => 'bot',
            'opted_out' => true, 'last_message_at' => now(),
        ]);

        [$res, $json] = $this->callTool($token, 'reply_to_conversation', [
            'conversation_id' => $convo->id, 'message' => 'Hello!',
        ]);

        $res->assertOk();
        $out = $json['result']['structuredContent'];
        $this->assertFalse($out['sent']);
        $this->assertSame('opted_out', $out['suppressed']);
    }

    public function test_reply_to_conversation_not_found(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'reply_to_conversation', [
            'conversation_id' => '00000000-0000-0000-0000-000000000000', 'message' => 'Hi',
        ]);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);
    }

    public function test_resolve_handoff(): void
    {
        $ws = $this->workspace();
        $page = $this->seedPage($ws);
        [$user, $token] = $this->client($ws);
        $convo = Conversation::create(['page_id' => $page->id, 'psid' => '11', 'status' => 'human']);

        [$res, $json] = $this->callTool($token, 'resolve_handoff', [
            'conversation_id' => $convo->id,
        ]);

        $res->assertOk();
        $this->assertTrue($json['result']['structuredContent']['resolved']);
        $this->assertSame('bot', $convo->fresh()->status);
    }

    public function test_resolve_handoff_already_bot(): void
    {
        $ws = $this->workspace();
        $page = $this->seedPage($ws);
        [$user, $token] = $this->client($ws);
        $convo = Conversation::create(['page_id' => $page->id, 'psid' => '11', 'status' => 'bot']);

        [$res, $json] = $this->callTool($token, 'resolve_handoff', [
            'conversation_id' => $convo->id,
        ]);

        $res->assertOk();
        $this->assertFalse($json['result']['structuredContent']['resolved']);
    }

    // ------------------------------------------------------------------
    // Orders
    // ------------------------------------------------------------------

    public function test_update_order_status(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        $order = $this->seedOrder($ws);

        [$res, $json] = $this->callTool($token, 'update_order_status', [
            'order_id' => $order->id, 'status' => 'confirmed',
        ]);

        $res->assertOk();
        $this->assertSame('confirmed', $json['result']['structuredContent']['order']['status']);
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_update_order_status_rejects_invalid_status(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        $order = $this->seedOrder($ws);

        [$res, $json] = $this->callTool($token, 'update_order_status', [
            'order_id' => $order->id, 'status' => 'flying',
        ]);

        $res->assertOk();
        $this->assertSame(-32602, $json['error']['code']);
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_update_order_status_cross_workspace_not_found(): void
    {
        $wsA = $this->workspace('A');
        $wsB = $this->workspace('B');
        [$user, $token] = $this->client($wsA);
        $order = $this->seedOrder($wsB);

        [$res, $json] = $this->callTool($token, 'update_order_status', [
            'order_id' => $order->id, 'status' => 'confirmed',
        ]);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);
    }

    // ------------------------------------------------------------------
    // FAQs
    // ------------------------------------------------------------------

    public function test_promote_faq(): void
    {
        $ws = $this->workspace();
        $this->seedCatalog($ws);
        [$user, $token] = $this->client($ws);
        $uq = UnansweredQuestion::create([
            'workspace_id' => $ws->id, 'question' => 'Do you deliver outside Dhaka?',
        ]);

        [$res, $json] = $this->callTool($token, 'promote_faq', [
            'unanswered_id' => $uq->id, 'answer' => 'Yes, all over Bangladesh via courier.',
        ]);

        $res->assertOk();
        $this->assertTrue($json['result']['structuredContent']['ok']);
        $this->assertNotNull($uq->fresh()->resolved_at);

        $kb = ProductSource::where('workspace_id', $ws->id)->first()->knowledge_base;
        $this->assertSame('Do you deliver outside Dhaka?', $kb[count($kb) - 1]['question']);
    }

    public function test_promote_faq_without_product_source(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        $uq = UnansweredQuestion::create([
            'workspace_id' => $ws->id, 'question' => 'Q?',
        ]);

        [$res, $json] = $this->callTool($token, 'promote_faq', [
            'unanswered_id' => $uq->id, 'answer' => 'A.',
        ]);

        $res->assertOk();
        $this->assertSame(-32602, $json['error']['code']);
        $this->assertSame('no_product_source', $json['error']['data']['code']);
    }

    // ------------------------------------------------------------------
    // Guards: daily budget, write throttle, PII redaction
    // ------------------------------------------------------------------

    public function test_daily_budget_blocks_after_limit(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        // Direct assignment: Sanctum's fillable does not include the column.
        $accessToken = $user->tokens()->first();
        $accessToken->mcp_daily_budget = 2;
        $accessToken->save();

        $this->callTool($token, 'list_coupons');
        $this->callTool($token, 'list_coupons');
        [$res, $json] = $this->callTool($token, 'list_coupons');

        $res->assertOk();
        $this->assertSame(-32029, $json['error']['code']);
        $this->assertSame(429, $json['error']['data']['rest_code']);
        $this->assertArrayHasKey('retry_after', $json['error']['data']);
    }

    public function test_write_throttle_limits_to_10_per_minute(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        $order = $this->seedOrder($ws);

        for ($i = 0; $i < 10; $i++) {
            [, $json] = $this->callTool($token, 'update_order_status', [
                'order_id' => $order->id, 'status' => 'confirmed',
            ]);
            $this->assertArrayNotHasKey('error', $json);
        }

        [$res, $json] = $this->callTool($token, 'update_order_status', [
            'order_id' => $order->id, 'status' => 'confirmed',
        ]);

        $res->assertOk();
        $this->assertSame(-32029, $json['error']['code']);
        $this->assertSame(429, $json['error']['data']['rest_code']);
    }

    public function test_pii_redaction_masks_phone_and_address(): void
    {
        $ws = $this->workspace();
        $ws->updateSettings(['mcp_redact_pii' => true]);
        [$user, $token] = $this->client($ws);
        $order = $this->seedOrder($ws);

        [$res, $json] = $this->callTool($token, 'get_order', ['order_id' => $order->id]);

        $res->assertOk();
        $out = $json['result']['structuredContent']['order'];
        $this->assertSame('*******5678', $out['customer_phone']);
        $this->assertSame('[redacted]', $out['customer_address']);
        // Name is not PII-masked per the plan (phone/address only).
        $this->assertSame('Rahim', $out['customer_name']);
    }

    public function test_pii_redaction_off_by_default(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        $order = $this->seedOrder($ws);

        [$res, $json] = $this->callTool($token, 'get_order', ['order_id' => $order->id]);

        $res->assertOk();
        $out = $json['result']['structuredContent']['order'];
        $this->assertSame('01712345678', $out['customer_phone']);
    }

    // ------------------------------------------------------------------
    // Audit
    // ------------------------------------------------------------------

    public function test_write_calls_are_audited(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        $order = $this->seedOrder($ws);

        $this->callTool($token, 'update_order_status', [
            'order_id' => $order->id, 'status' => 'confirmed',
        ]);

        $this->assertSame(1, McpToolCall::where('tool_name', 'update_order_status')
            ->where('status', 'ok')->count());
    }

    // ------------------------------------------------------------------
    // Admin token budget endpoint
    // ------------------------------------------------------------------

    public function test_admin_can_set_token_budget(): void
    {
        [$admin, $adminToken] = $this->admin();
        [$user] = $this->client($this->workspace());
        $tokenId = $user->tokens()->first()->id;

        $res = $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->patchJson('/api/admin/tokens/'.$tokenId, ['mcp_daily_budget' => 500]);

        $res->assertOk();
        $this->assertSame(500, $res->json('token.mcp_daily_budget'));
        $this->assertSame(500, (int) $user->tokens()->first()->fresh()->mcp_daily_budget);
    }

    public function test_admin_can_clear_token_budget(): void
    {
        [$admin, $adminToken] = $this->admin();
        [$user] = $this->client($this->workspace());
        $tokenId = $user->tokens()->first()->id;

        $res = $this->withHeader('Authorization', 'Bearer '.$adminToken)
            ->patchJson('/api/admin/tokens/'.$tokenId, ['mcp_daily_budget' => null]);

        $res->assertOk();
        $this->assertNull($res->json('token.mcp_daily_budget'));
    }

    public function test_client_cannot_set_token_budget(): void
    {
        [$user, $token] = $this->client($this->workspace());
        $tokenId = $user->tokens()->first()->id;

        $res = $this->withHeader('Authorization', 'Bearer '.$token)
            ->patchJson('/api/admin/tokens/'.$tokenId, ['mcp_daily_budget' => 500]);

        $res->assertForbidden();
    }
}
