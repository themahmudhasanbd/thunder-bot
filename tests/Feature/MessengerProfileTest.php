<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\ManualCatalogAdapter;
use App\Services\ThunderBot\StoreTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Messenger Profile API surface: GET_STARTED / ice breakers / persistent menu
 * endpoints, the thunderbot:messenger-profile artisan command, and the
 * track_order AI tool (by order number and by phone).
 *
 * NOTE: Meta removed the `greeting` field from the Messenger Profile API;
 * ice breakers are its supported replacement.
 */
class MessengerProfileTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;
    protected User $client;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.graph_version', 'v25.0');

        $this->workspace = Workspace::create(['name' => 'Test Store', 'slug' => 'test-store-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '555666777',
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'Test Catalog',
            'config' => ['catalog' => [
                ['id' => 'p1', 'name' => 'Test Backpack', 'price' => 1500, 'currency' => '৳', 'stock' => 5],
            ]],
            'bot_persona' => 'Test persona.',
            'knowledge_base' => [],
        ]);

        $this->client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $this->client->createToken('dashboard')->plainTextToken;
    }

    protected function authHeaders(): array
    {
        return ['Authorization' => 'Bearer '.$this->clientToken];
    }

    // ------------------------------------------------- artisan command

    public function test_artisan_profile_show_displays_current_profile(): void
    {
        Http::fake([
            'graph.facebook.com*' => Http::response([
                'data' => [[
                    'ice_breakers' => [
                        ['question' => 'What can I shop?', 'payload' => 'browse'],
                    ],
                    'get_started' => ['payload' => 'GET_STARTED'],
                    'persistent_menu' => [[
                        'locale' => 'default',
                        'call_to_actions' => [
                            ['type' => 'postback', 'title' => 'Shop', 'payload' => 'browse'],
                        ],
                    ]],
                ]],
            ], 200),
        ]);

        $exit = Artisan::call('thunderbot:messenger-profile', ['page' => '555666777', '--show' => true]);
        $output = Artisan::output();

        $this->assertEquals(0, $exit);
        $this->assertStringContainsString('What can I shop?', $output);
        $this->assertStringContainsString('Shop', $output);
    }

    public function test_artisan_profile_defaults_pushes_get_started_ice_breakers_and_menu(): void
    {
        Http::fake([
            'graph.facebook.com*' => Http::response(['result' => 'success'], 200),
        ]);

        $exit = Artisan::call('thunderbot:messenger-profile', ['page' => (string) $this->page->id, '--defaults' => true]);

        $this->assertEquals(0, $exit);
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'messenger_profile')) {
                return false;
            }
            $data = $request->data();
            if (($data['get_started']['payload'] ?? null) !== 'GET_STARTED') {
                return false;
            }
            $breakers = $data['ice_breakers'][0]['call_to_actions'] ?? [];
            $breakerPayloads = array_column($breakers, 'payload');
            if ($breakerPayloads !== ['browse', 'track_order', 'human_handoff']) {
                return false;
            }
            $menu = $data['persistent_menu'][0]['call_to_actions'] ?? [];
            $payloads = array_column($menu, 'payload');
            return $payloads === ['browse', 'track_order', 'human_handoff'];
        });
    }

    // ------------------------------------------------- profile endpoints

    public function test_client_profile_get_returns_shaped_profile(): void
    {
        Http::fake([
            'graph.facebook.com*' => Http::response([
                'data' => [[
                    'ice_breakers' => [
                        ['question' => 'Show me deals', 'payload' => 'browse'],
                    ],
                    'get_started' => ['payload' => 'GET_STARTED'],
                    'persistent_menu' => [[
                        'locale' => 'default',
                        'call_to_actions' => [
                            ['type' => 'postback', 'title' => 'Shop', 'payload' => 'browse'],
                        ],
                    ]],
                ]],
            ], 200),
        ]);

        $response = $this->withHeaders($this->authHeaders())
            ->getJson("/api/client/pages/{$this->page->id}/profile");

        $response->assertOk()
            ->assertJsonPath('profile.ice_breakers.0.question', 'Show me deals')
            ->assertJsonPath('profile.ice_breakers.0.payload', 'browse')
            ->assertJsonPath('profile.get_started', true)
            ->assertJsonPath('profile.persistent_menu.0.title', 'Shop');
    }

    public function test_client_profile_put_pushes_to_meta(): void
    {
        Http::fake([
            'graph.facebook.com*' => Http::response(['result' => 'success'], 200),
        ]);

        $response = $this->withHeaders($this->authHeaders())->putJson(
            "/api/client/pages/{$this->page->id}/profile",
            [
                'ice_breakers' => [
                    ['question' => 'What is new?', 'payload' => 'browse'],
                ],
                'persistent_menu' => [
                    ['title' => 'Shop', 'payload' => 'browse'],
                    ['title' => 'Help', 'payload' => 'human_handoff'],
                ],
            ]
        );

        $response->assertOk()->assertJsonPath('ok', true);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'messenger_profile'));
    }

    public function test_profile_endpoints_reject_other_workspace_page(): void
    {
        $other = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        $otherPage = Page::create([
            'workspace_id' => $other->id,
            'page_id' => '999888777',
            'name' => 'Other Page',
            'encrypted_token' => Crypt::encryptString('fake-token-2'),
        ]);

        $this->withHeaders($this->authHeaders())
            ->getJson("/api/client/pages/{$otherPage->id}/profile")
            ->assertForbidden();

        $this->withHeaders($this->authHeaders())
            ->putJson("/api/client/pages/{$otherPage->id}/profile", ['ice_breakers' => [['question' => 'x', 'payload' => 'y']]])
            ->assertForbidden();
    }

    // ------------------------------------------------- track_order tool

    protected function makeConversation(): Conversation
    {
        return Conversation::create([
            'page_id' => $this->page->id,
            'psid' => 'psid-'.uniqid(),
            'status' => 'bot',
        ]);
    }

    protected function makeOrder(string $phone): Order
    {
        return Order::create([
            'workspace_id' => $this->workspace->id,
            'order_number' => 'TB-'.strtoupper(uniqid()),
            'customer_name' => 'Test Buyer',
            'customer_phone' => $phone,
            'customer_address' => 'Dhaka',
            'items' => [['product_id' => 'p1', 'name' => 'Test Backpack', 'price' => 1500, 'qty' => 1, 'line_total' => 1500]],
            'total' => 1500,
            'status' => 'pending',
        ]);
    }

    public function test_track_order_finds_by_order_number(): void
    {
        $order = $this->makeOrder('01711111111');
        $conversation = $this->makeConversation();
        $adapter = new ManualCatalogAdapter($this->page->workspace->productSources()->first());

        $result = StoreTools::execute('track_order', ['query' => $order->order_number], $adapter, $conversation);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertEquals($order->order_number, $result['order']['order_number']);
        $this->assertEquals('pending', $result['order']['status']);
    }

    public function test_track_order_finds_by_phone_number(): void
    {
        $order = $this->makeOrder('01722222222');
        $conversation = $this->makeConversation();
        $adapter = new ManualCatalogAdapter($this->page->workspace->productSources()->first());

        $result = StoreTools::execute('track_order', ['query' => '017 2222 2222'], $adapter, $conversation);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertEquals($order->order_number, $result['order']['order_number']);
    }

    public function test_track_order_misses_unknown_query(): void
    {
        $conversation = $this->makeConversation();
        $adapter = new ManualCatalogAdapter($this->page->workspace->productSources()->first());

        $result = StoreTools::execute('track_order', ['query' => 'TB-NOPE'], $adapter, $conversation);

        $this->assertArrayHasKey('error', $result);
    }
}
