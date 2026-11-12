<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Coupon;
use App\Models\McpToolCall;
use App\Models\Order;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * MCP Phase 1 (read-only) server: JSON-RPC transport, auth/abilities,
 * workspace isolation, tool dispatch and audit logging.
 */
class McpServerTest extends TestCase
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

    private function workspace(string $name = 'Shop'): Workspace
    {
        return Workspace::create(['name' => $name, 'slug' => 'ws-'.uniqid()]);
    }

    private function client(Workspace $ws, array $abilities = ['mcp:read']): array
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client-'.uniqid().'@example.com',
            'password' => 'secret', 'role' => 'client',
            'workspace_id' => $ws->id, 'is_active' => true,
        ]);

        return [$user, $user->createToken('mcp-test', $abilities)->plainTextToken];
    }

    private function admin(array $abilities = ['mcp:read']): string
    {
        $user = User::create([
            'name' => 'Admin', 'email' => 'admin-'.uniqid().'@example.com',
            'password' => 'secret', 'role' => 'admin', 'is_active' => true,
        ]);

        return $user->createToken('mcp-admin', $abilities)->plainTextToken;
    }

    private function mcp(?string $token, string $method, array $params = [], $id = 1)
    {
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

    private function seedPage(Workspace $ws): Page
    {
        return Page::create([
            'workspace_id' => $ws->id,
            'page_id' => '9'.random_int(10000000000000, 99999999999999),
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
    }

    // ------------------------------------------------------------------
    // Transport
    // ------------------------------------------------------------------

    public function test_initialize_returns_server_info(): void
    {
        [$user, $token] = $this->client($this->workspace());

        $res = $this->mcp($token, 'initialize', ['protocolVersion' => '2025-06-18']);

        $res->assertOk();
        $res->assertJsonPath('result.serverInfo.name', 'thunder-bot');
        $res->assertJsonPath('result.protocolVersion', '2025-06-18');
        $this->assertArrayHasKey('tools', $res->json('result.capabilities'));
    }

    public function test_tools_list_returns_all_phase1_and_phase2_tools(): void
    {
        [$user, $token] = $this->client($this->workspace());

        $res = $this->mcp($token, 'tools/list');

        $res->assertOk();
        $names = array_column($res->json('result.tools'), 'name');
        foreach (['search_products', 'get_product', 'list_orders', 'get_order', 'sales_analytics', 'list_conversations', 'get_conversation', 'billing_status', 'list_invoices', 'list_coupons', 'thunderbot_help',
                  'create_coupon', 'update_coupon', 'create_broadcast', 'update_product',
                  'reply_to_conversation', 'resolve_handoff', 'update_order_status', 'promote_faq'] as $expected) {
            $this->assertContains($expected, $names);
        }
        $this->assertCount(19, $names);
    }

    public function test_unknown_method_returns_method_not_found(): void
    {
        [$user, $token] = $this->client($this->workspace());

        $res = $this->mcp($token, 'tools/delete');

        $res->assertOk();
        $this->assertSame(-32601, $res->json('error.code'));
    }

    public function test_malformed_body_returns_invalid_request(): void
    {
        [$user, $token] = $this->client($this->workspace());

        $res = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/mcp', ['hello' => 'world']);

        $res->assertOk();
        $this->assertSame(-32600, $res->json('error.code'));
    }

    // ------------------------------------------------------------------
    // Auth
    // ------------------------------------------------------------------

    public function test_unauthenticated_gets_401(): void
    {
        $res = $this->mcp(null, 'tools/list');

        $res->assertUnauthorized();
    }

    public function test_token_without_mcp_ability_gets_403(): void
    {
        [$user, $token] = $this->client($this->workspace(), ['*']);
        // '*' passes. Use a token with an unrelated ability.
        $plain = User::create([
            'name' => 'C2', 'email' => 'c2-'.uniqid().'@example.com', 'password' => 'secret',
            'role' => 'client', 'workspace_id' => $user->workspace_id, 'is_active' => true,
        ])->createToken('nope', ['other:scope'])->plainTextToken;

        $res = $this->mcp($plain, 'tools/list');

        $res->assertForbidden();
        $this->assertSame('mcp_ability_required', $res->json('code'));
    }

    public function test_wildcard_token_passes_ability_check(): void
    {
        [$user, $token] = $this->client($this->workspace(), ['*']);

        $res = $this->mcp($token, 'tools/list');

        $res->assertOk();
    }

    public function test_admin_role_token_rejected(): void
    {
        $token = $this->admin(['mcp:read']);

        $res = $this->mcp($token, 'tools/list');

        $res->assertForbidden();
        $this->assertSame('mcp_client_only', $res->json('code'));
    }

    // ------------------------------------------------------------------
    // Tools
    // ------------------------------------------------------------------

    public function test_search_products_and_get_product(): void
    {
        $ws = $this->workspace();
        $this->seedCatalog($ws);
        [$user, $token] = $this->client($ws);

        [$res, $json] = $this->callTool($token, 'search_products', ['query' => 'backpack']);
        $res->assertOk();
        $this->assertSame(1, $json['result']['structuredContent']['count']);
        $this->assertSame('Demo Backpack', $json['result']['structuredContent']['products'][0]['name']);

        [$res2, $json2] = $this->callTool($token, 'get_product', ['product_id' => 'p2']);
        $res2->assertOk();
        $this->assertSame('Demo Mug', $json2['result']['structuredContent']['product']['name']);
    }

    public function test_get_product_not_found_maps_to_jsonrpc_error(): void
    {
        $ws = $this->workspace();
        $this->seedCatalog($ws);
        [$user, $token] = $this->client($ws);

        [$res, $json] = $this->callTool($token, 'get_product', ['product_id' => 'nope']);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);
        $this->assertSame(404, $json['error']['data']['rest_code']);
    }

    public function test_search_products_without_catalog_returns_empty(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'search_products', ['query' => 'x']);

        $res->assertOk();
        $this->assertSame(0, $json['result']['structuredContent']['count']);
    }

    public function test_list_and_get_order(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        $order = Order::create([
            'workspace_id' => $ws->id, 'customer_name' => 'Rahim',
            'customer_phone' => '01700000000', 'customer_address' => 'Dhaka',
            'items' => [['name' => 'Bag', 'price' => 1000, 'qty' => 1]],
            'total' => 1000,
        ]);

        [$res, $json] = $this->callTool($token, 'list_orders', ['search' => 'Rahim']);
        $res->assertOk();
        $this->assertSame(1, $json['result']['structuredContent']['meta']['total']);

        [$res2, $json2] = $this->callTool($token, 'get_order', ['order_id' => $order->id]);
        $res2->assertOk();
        $this->assertSame('Rahim', $json2['result']['structuredContent']['order']['customer_name']);
    }

    public function test_cross_workspace_order_is_not_visible(): void
    {
        $wsA = $this->workspace('A');
        $wsB = $this->workspace('B');
        [$user, $token] = $this->client($wsA);
        $order = Order::create([
            'workspace_id' => $wsB->id, 'customer_name' => 'Other',
            'customer_phone' => '01800000000', 'customer_address' => 'CTG',
            'items' => [], 'total' => 500,
        ]);

        [$res, $json] = $this->callTool($token, 'get_order', ['order_id' => $order->id]);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);

        [$res2, $json2] = $this->callTool($token, 'list_orders', []);
        $this->assertSame(0, $json2['result']['structuredContent']['meta']['total']);
    }

    public function test_sales_analytics(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);

        [$res, $json] = $this->callTool($token, 'sales_analytics', ['range_days' => 7]);

        $res->assertOk();
        $this->assertArrayHasKey('analytics', $json['result']['structuredContent']);
    }

    public function test_list_and_get_conversation(): void
    {
        $ws = $this->workspace();
        $page = $this->seedPage($ws);
        [$user, $token] = $this->client($ws);
        $convo = Conversation::create(['page_id' => $page->id, 'psid' => '424242', 'status' => 'bot']);

        [$res, $json] = $this->callTool($token, 'list_conversations', ['search' => '424242']);
        $res->assertOk();
        $this->assertSame(1, $json['result']['structuredContent']['meta']['total']);

        [$res2, $json2] = $this->callTool($token, 'get_conversation', ['conversation_id' => $convo->id]);
        $res2->assertOk();
        $this->assertSame('424242', $json2['result']['structuredContent']['conversation']['psid']);
    }

    public function test_cross_workspace_conversation_is_not_visible(): void
    {
        $wsA = $this->workspace('A');
        $wsB = $this->workspace('B');
        $pageB = $this->seedPage($wsB);
        [$user, $token] = $this->client($wsA);
        $convo = Conversation::create(['page_id' => $pageB->id, 'psid' => '999', 'status' => 'bot']);

        [$res, $json] = $this->callTool($token, 'get_conversation', ['conversation_id' => $convo->id]);

        $res->assertOk();
        $this->assertSame(-32004, $json['error']['code']);
    }

    public function test_billing_status(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);

        [$res, $json] = $this->callTool($token, 'billing_status', []);

        $res->assertOk();
        $sc = $json['result']['structuredContent'];
        $this->assertArrayHasKey('plan', $sc);
        $this->assertArrayHasKey('usage', $sc);
        $this->assertArrayHasKey('has_overdue', $sc);
    }

    public function test_list_invoices_and_coupons(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);
        Coupon::create([
            'workspace_id' => $ws->id, 'code' => 'MCP10', 'type' => 'percent',
            'value' => 10, 'is_active' => true,
        ]);

        [$res, $json] = $this->callTool($token, 'list_invoices', []);
        $res->assertOk();
        $this->assertArrayHasKey('invoices', $json['result']['structuredContent']);

        [$res2, $json2] = $this->callTool($token, 'list_coupons', []);
        $res2->assertOk();
        $this->assertSame(1, $json2['result']['structuredContent']['meta']['total']);
        $this->assertSame('MCP10', $json2['result']['structuredContent']['coupons'][0]['code']);
    }

    public function test_thunderbot_help(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'thunderbot_help', []);

        $res->assertOk();
        $this->assertStringContainsString('docs/mcp', $json['result']['structuredContent']['docs']);
    }

    public function test_unknown_tool_maps_to_method_not_found(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'delete_everything', []);

        $res->assertOk();
        $this->assertSame(-32601, $json['error']['code']);
    }

    public function test_invalid_args_map_to_invalid_params(): void
    {
        [$user, $token] = $this->client($this->workspace());

        [$res, $json] = $this->callTool($token, 'list_orders', ['per_page' => 500]);

        $res->assertOk();
        $this->assertSame(-32602, $json['error']['code']);
        $this->assertSame(422, $json['error']['data']['rest_code']);
    }

    public function test_tool_calls_are_audited(): void
    {
        $ws = $this->workspace();
        [$user, $token] = $this->client($ws);

        $this->callTool($token, 'thunderbot_help', []);
        $this->callTool($token, 'get_product', ['product_id' => 'nope']);

        $rows = McpToolCall::where('workspace_id', $ws->id)->orderBy('created_at')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('thunderbot_help', $rows[0]->tool_name);
        $this->assertSame('ok', $rows[0]->status);
        $this->assertSame('get_product', $rows[1]->tool_name);
        $this->assertSame('error', $rows[1]->status);
        $this->assertSame('-32004', $rows[1]->error_code);
        $this->assertSame((string) $user->id, (string) $rows[0]->user_id);
    }

    public function test_personal_token_accepts_mcp_abilities(): void
    {
        $ws = $this->workspace();
        [$user] = $this->client($ws);

        $res = $this->actingAs($user)->postJson('/api/auth/tokens', [
            'name' => 'claude',
            'abilities' => ['mcp:read'],
        ]);

        $res->assertCreated();
        $token = \Laravel\Sanctum\PersonalAccessToken::find($res->json('id'));
        $this->assertSame(['mcp:read'], $token->abilities);

        // The scoped token works against /mcp.
        $res2 = $this->mcp($res->json('token'), 'tools/list');
        $res2->assertOk();
    }

    public function test_personal_token_rejects_unknown_abilities(): void
    {
        $ws = $this->workspace();
        [$user] = $this->client($ws);

        $res = $this->actingAs($user)->postJson('/api/auth/tokens', [
            'name' => 'evil',
            'abilities' => ['admin:everything'],
        ]);

        $res->assertStatus(422);
    }
}
