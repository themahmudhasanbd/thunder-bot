<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\UnansweredQuestion;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\ManualCatalogAdapter;
use App\Services\ThunderBot\StoreTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Feature tests for the dashboard/API contract:
 * OAuth page connect, orders, opt-out/in, 24h suppression, webhook
 * idempotency, playground isolation, analytics, admin users, rate limits.
 */
class ThunderBotFeaturesTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;
    protected ProductSource $source;
    protected User $client;
    protected User $admin;
    protected string $clientToken;
    protected string $adminToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Config::set('messenger.ai_model', 'openai/gpt-4o-mini');
        Config::set('messenger.graph_version', 'v25.0');
        Config::set('messenger.app_secret', 'test-app-secret');

        $this->workspace = Workspace::create(['name' => 'Test Store', 'slug' => 'test-store-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '555666777',
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
        $this->source = ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'Test Catalog',
            'config' => ['catalog' => [
                [
                    'id' => 'p1', 'name' => 'Test Backpack', 'price' => 1500,
                    'currency' => '৳', 'category' => 'Bags', 'stock' => 5,
                    'image_url' => 'https://example.com/p1.webp',
                ],
            ]],
            'bot_persona' => 'Test persona: warm shop assistant.',
            'knowledge_base' => [],
        ]);

        $this->client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->admin = User::create([
            'name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'secret123',
            'role' => 'admin',
        ]);
        $this->clientToken = $this->client->createToken('dashboard')->plainTextToken;
        $this->adminToken = $this->admin->createToken('dashboard')->plainTextToken;
    }

    // ---------------------------------------------------------- helpers

    /**
     * NOTE: Http::fake() does not override an already-registered pattern,
     * so each test registers its own complete fake exactly once.
     */
    protected function fakeMessengerStack($openRouterStub): void
    {
        Http::fake([
            'graph.facebook.com*' => Http::response(['recipient_id' => '999', 'message_id' => 'mid.123'], 200),
            'openrouter.ai*' => $openRouterStub,
        ]);
    }

    protected function openRouterToolCall(string $name, array $args): array
    {
        return ['choices' => [['message' => [
            'role' => 'assistant',
            'content' => null,
            'tool_calls' => [[
                'id' => 'call_1',
                'type' => 'function',
                'function' => ['name' => $name, 'arguments' => json_encode($args)],
            ]],
        ]]]];
    }

    protected function openRouterText(string $text): array
    {
        return ['choices' => [['message' => ['role' => 'assistant', 'content' => $text]]]];
    }

    protected function inbound(array $messaging): array
    {
        return ['object' => 'page', 'entry' => [['id' => '555666777', 'messaging' => $messaging]]];
    }

    protected function textMessage(string $mid, string $text, ?int $timestampMs = null): array
    {
        $msg = ['sender' => ['id' => 'user-1'], 'message' => ['mid' => $mid, 'text' => $text]];
        if ($timestampMs) {
            $msg['timestamp'] = $timestampMs;
        }

        return $msg;
    }

    protected function signedPost(array $payload)
    {
        $body = json_encode($payload);
        $sig = 'sha256='.hash_hmac('sha256', $body, 'test-app-secret');

        return $this->call('POST', '/webhooks/messenger', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $body);
    }

    protected function conversation(string $psid = 'user-1'): Conversation
    {
        return Conversation::create(['page_id' => $this->page->id, 'psid' => $psid, 'status' => 'bot']);
    }

    protected function assertNoGraphSend(): void
    {
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString(
                'graph.facebook.com/v25.0/555666777/messages',
                $request->url(),
                'Expected no Messenger send, but one was attempted.'
            );
        }
    }

    // ------------------------------------------------- webhook idempotency

    public function test_duplicate_webhook_payload_returns_event_duplicate(): void
    {
        $payload = $this->inbound([$this->textMessage('m-dup', 'hello')]);

        $first = $this->signedPost($payload);
        $first->assertOk();
        $this->assertEquals('EVENT_RECEIVED', $first->getContent());

        $second = $this->signedPost($payload);
        $second->assertOk();
        $this->assertEquals('EVENT_DUPLICATE', $second->json('status'));
    }

    public function test_webhook_with_bad_signature_is_rejected(): void
    {
        $body = json_encode($this->inbound([]));

        $this->call('POST', '/webhooks/messenger', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=wrong',
        ], $body)->assertForbidden();
    }

    // ------------------------------------------------------- opt-out flow

    public function test_stop_keyword_opts_out_and_sends_one_confirmation(): void
    {
        $this->fakeMessengerStack($this->openRouterText('unused'));

        $conv = $this->conversation();

        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-stop', 'stop')])
        );

        $conv->refresh();
        $this->assertTrue((bool) $conv->opted_out);

        $confirmation = $conv->messages()->where('direction', 'out')->where('sender', 'bot')->first();
        $this->assertNotNull($confirmation);
        $this->assertStringContainsString('unsubscribed', $confirmation->body);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_bengali_stop_keyword_opts_out(): void
    {
        $this->fakeMessengerStack($this->openRouterText('unused'));

        $conv = $this->conversation();

        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-stop-bn', 'বন্ধ করুন')])
        );

        $this->assertTrue((bool) $conv->fresh()->opted_out);
    }

    public function test_opted_out_conversation_stays_silent(): void
    {
        $this->fakeMessengerStack($this->openRouterText('This should never send'));

        $conv = $this->conversation();
        $conv->update(['opted_out' => true, 'last_customer_message_at' => now()]);

        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-silent', 'hello??')])
        );

        // Inbound is stored; nothing is sent back.
        $this->assertEquals(1, $conv->messages()->where('direction', 'in')->count());
        $this->assertEquals(0, $conv->messages()->where('direction', 'out')->count());
        $this->assertNoGraphSend();
    }

    public function test_start_keyword_opts_back_in(): void
    {
        $this->fakeMessengerStack($this->openRouterText('unused'));

        $conv = $this->conversation();
        $conv->update(['opted_out' => true]);

        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-start', 'start')])
        );

        $this->assertFalse((bool) $conv->fresh()->opted_out);
        $this->assertTrue(
            $conv->messages()->where('direction', 'out')->where('sender', 'bot')->exists()
        );
    }

    // --------------------------------------------------- 24h suppression

    public function test_reply_outside_24h_window_is_suppressed(): void
    {
        $this->fakeMessengerStack($this->openRouterText('Late reply that must not send'));

        $conv = $this->conversation();
        $oldTs = now()->subHours(25)->valueOf(); // milliseconds

        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-old', 'is anyone there?', $oldTs)])
        );

        $conv->refresh();
        // The window clock follows the customer's actual message time.
        $this->assertTrue($conv->last_customer_message_at->lt(now()->subHours(24)));

        // Inbound stored, bot stayed silent.
        $this->assertEquals(1, $conv->messages()->where('direction', 'in')->count());
        $this->assertEquals(0, $conv->messages()->where('direction', 'out')->count());
        $this->assertNoGraphSend();
    }

    public function test_replayed_old_timestamp_does_not_move_window_clock_back(): void
    {
        $this->fakeMessengerStack($this->openRouterText('Fresh reply'));

        $conv = $this->conversation();

        // A fresh message first: the window clock is now.
        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-fresh', 'hello')])
        );

        // Then a delayed/replayed event carrying a 48h-old timestamp.
        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-replay', 'hello again', now()->subHours(48)->valueOf())])
        );

        $conv->refresh();
        // The clock never moves backwards: still inside the window.
        $this->assertTrue($conv->last_customer_message_at->gt(now()->subHours(24)));

        // Both inbound messages stored, both replies sent (none suppressed).
        $this->assertEquals(2, $conv->messages()->where('direction', 'in')->count());
        $this->assertEquals(2, $conv->messages()->where('direction', 'out')->count());
    }

    public function test_future_timestamp_is_capped_at_now(): void
    {
        $this->fakeMessengerStack($this->openRouterText('Hi'));

        $conv = $this->conversation();

        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-future', 'hi', now()->addHour()->valueOf())])
        );

        $conv->refresh();
        $this->assertTrue($conv->last_customer_message_at->lte(now()));
    }

    public function test_manual_reply_outside_window_reports_suppression(): void
    {
        $this->fakeMessengerStack($this->openRouterText('unused'));

        $conv = $this->conversation();
        $conv->update(['last_customer_message_at' => now()->subHours(25)]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->postJson("/api/client/conversations/{$conv->id}/reply", ['text' => 'Hi there']);

        $response->assertOk();
        $this->assertNull($response->json('message'));
        $this->assertEquals('outside_24h_window', $response->json('suppressed'));
        $this->assertEquals(0, $conv->messages()->where('direction', 'out')->count());
    }

    public function test_manual_reply_inside_window_sends(): void
    {
        $this->fakeMessengerStack($this->openRouterText('unused'));

        $conv = $this->conversation();
        $conv->update(['last_customer_message_at' => now()]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->postJson("/api/client/conversations/{$conv->id}/reply", ['text' => 'Hi, how can I help?']);

        $response->assertOk();
        $this->assertEquals('Hi, how can I help?', $response->json('message.body'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    // ------------------------------------------------- orders via chat

    public function test_chat_create_order_persists_and_lists(): void
    {
        $this->fakeMessengerStack(Http::sequence()
            ->push($this->openRouterToolCall('create_order', [
                'items' => [['product_id' => 'p1', 'qty' => 2]],
                'customer' => ['name' => 'Rahim', 'phone' => '01711111111', 'address' => 'Dhaka'],
            ]))
            ->push($this->openRouterText('Order confirmed!')));

        ProcessMessengerEvent::dispatchSync(
            $this->inbound([$this->textMessage('m-order', 'I want to order the backpack, name Rahim, phone 01711111111, address Dhaka')])
        );

        $this->assertEquals(1, Order::count());
        $order = Order::first();
        $this->assertStringStartsWith('TB-', $order->order_number);
        $this->assertEquals('pending', $order->status);
        $this->assertEquals('Rahim', $order->customer_name);
        $this->assertEquals(3000.0, (float) $order->total);
        $this->assertEquals($this->workspace->id, $order->workspace_id);

        // Client lists it through the dashboard API.
        $response = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/orders');
        $response->assertOk();
        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals($order->order_number, $data[0]['order_number']);
        $this->assertArrayHasKey('items', $data[0]);
        $this->assertArrayHasKey('customer_name', $data[0]);
        $this->assertArrayHasKey('customer_phone', $data[0]);
        $this->assertEquals('Rahim', $data[0]['customer_name']);
        $this->assertEquals('pending', $data[0]['status']);
        $this->assertEquals(3000.0, (float) $data[0]['total']);

        // Client updates the status.
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->putJson("/api/client/orders/{$order->id}", ['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('order.status', 'confirmed');

        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->putJson("/api/client/orders/{$order->id}", ['status' => 'bogus'])
            ->assertStatus(422);
    }

    public function test_admin_orders_list_scoped_updates(): void
    {
        $order = Order::create([
            'workspace_id' => $this->workspace->id,
            'customer_name' => 'Karim', 'customer_phone' => '01822222222',
            'items' => [], 'total' => 500, 'currency' => '৳',
        ]);
        $order->refresh(); // order_number assigned on create

        $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->getJson('/api/admin/orders')
            ->assertOk()
            ->assertJsonPath('data.0.order_number', $order->order_number)
            ->assertJsonPath('data.0.workspace.name', 'Test Store');

        $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->putJson("/api/admin/orders/{$order->id}", ['status' => 'shipped'])
            ->assertOk()
            ->assertJsonPath('order.status', 'shipped');
    }

    // ------------------------------------------------------- playground

    public function test_playground_returns_reply_without_persistence(): void
    {
        $this->fakeMessengerStack(Http::sequence()
            ->push($this->openRouterToolCall('create_order', [
                'items' => [['product_id' => 'p1', 'qty' => 1]],
                'customer' => ['name' => 'Test', 'phone' => '01700000000', 'address' => 'Dhaka'],
            ]))
            ->push($this->openRouterText('Here is your order preview.')));

        $response = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->postJson('/api/client/playground/chat', [
                'message' => 'I want to buy the backpack',
                'history' => [['role' => 'user', 'content' => 'hi']],
            ]);

        $response->assertOk();
        $this->assertEquals('Here is your order preview.', $response->json('reply'));
        $this->assertEquals(['create_order'], $response->json('tool_calls'));

        // Nothing persisted — no conversations, messages, orders.
        $this->assertEquals(0, Conversation::count());
        $this->assertEquals(0, Message::count());
        $this->assertEquals(0, Order::count());

        // The onboarding step is marked as tested.
        $this->assertNotNull($this->workspace->fresh()->setting('playground_tested_at'));
    }

    public function test_flag_unanswered_dry_run_in_test_mode(): void
    {
        $conv = $this->conversation();
        $adapter = new ManualCatalogAdapter($this->source);

        $result = StoreTools::execute(
            'flag_unanswered',
            ['question' => 'Do you ship to Chittagong?'],
            $adapter,
            $conv,
            true // test mode: no persistence
        );

        $this->assertTrue($result['ok'] ?? false);
        $this->assertEquals(0, UnansweredQuestion::count());

        $result = StoreTools::execute(
            'flag_unanswered',
            ['question' => 'Do you ship to Chittagong?'],
            $adapter,
            $conv,
            false
        );

        $this->assertEquals(1, UnansweredQuestion::count());

        // Client resolves it through the dashboard.
        $q = UnansweredQuestion::first();
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/unanswered')
            ->assertOk()
            ->assertJsonPath('data.0.question', 'Do you ship to Chittagong?');

        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->postJson("/api/client/unanswered/{$q->id}/resolve")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertNotNull($q->fresh()->resolved_at);
    }

    // ------------------------------------------------------- analytics

    public function test_client_analytics_shape(): void
    {
        $conv = $this->conversation();
        $in = $conv->messages()->create(['direction' => 'in', 'body' => 'hi', 'created_at' => now()->subDays(2)]);
        $conv->messages()->create([
            'direction' => 'out', 'sender' => 'bot', 'body' => 'hello',
            'created_at' => now()->subDays(2)->addMinute(),
        ]);
        $conv->update(['created_at' => now()->subDays(2)]);

        Order::create([
            'workspace_id' => $this->workspace->id,
            'customer_name' => 'N', 'customer_phone' => '017',
            'items' => [], 'total' => 1500, 'currency' => '৳',
            'created_at' => now()->subDay(),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/analytics?range=7');

        $response->assertOk();
        $body = $response->json();
        $this->assertCount(7, $body['messages_per_day']);
        $this->assertArrayHasKey('inbound', $body['messages_per_day'][0]);
        $this->assertArrayHasKey('outbound', $body['messages_per_day'][0]);
        $this->assertEquals(1, $body['totals']['conversations']);
        $this->assertEquals(1, $body['totals']['messages_in']);
        $this->assertEquals(1, $body['totals']['messages_out']);
        $this->assertEquals(1, $body['totals']['orders']);
        $this->assertEquals(1500.0, (float) $body['totals']['orders_total']);
        $this->assertEquals(60.0, (float) $body['median_first_response_seconds']);

        // Another workspace's data must not leak in.
        $other = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        Order::create([
            'workspace_id' => $other->id,
            'customer_name' => 'X', 'customer_phone' => '019',
            'items' => [], 'total' => 99999, 'currency' => '৳',
        ]);

        $again = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/analytics?range=7');
        $this->assertEquals(1500.0, (float) $again->json('totals.orders_total'));
    }

    // ------------------------------------------------------ admin users

    public function test_admin_user_crud_and_deactivation(): void
    {
        // Create a client — workspace + manual catalog are provisioned.
        $created = $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->postJson('/api/admin/users', [
                'name' => 'New Client',
                'email' => 'newclient@example.com',
                'password' => 'secret123',
                'role' => 'client',
                'workspace_name' => 'New Client Store',
            ])
            ->assertCreated()
            ->json();

        $this->assertEquals('newclient@example.com', $created['user']['email']);
        $this->assertTrue($created['user']['is_active']);
        $this->assertEquals('New Client Store', $created['workspace']['name']);

        $wsId = $created['workspace']['id'];
        $this->assertEquals(1, ProductSource::where('workspace_id', $wsId)->where('type', 'manual')->count());

        // Deactivate.
        $userId = $created['user']['id'];
        $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->putJson("/api/admin/users/{$userId}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('user.is_active', false);

        // Deactivated users cannot log in.
        $this->postJson('/api/login', [
            'email' => 'newclient@example.com',
            'password' => 'secret123',
        ])->assertForbidden();

        // Listed with workspace.
        $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonFragment(['email' => 'newclient@example.com']);
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong'])
                ->assertUnauthorized();
        }

        $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong'])
            ->assertStatus(429);
    }

    // ------------------------------------------------------- oauth flow

    protected function fakeMetaOAuth(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            $data = $request->data();

            if (str_contains($url, 'oauth/access_token')) {
                return isset($data['code'])
                    ? Http::response(['access_token' => 'short-lived-token'])
                    : Http::response(['access_token' => 'long-lived-token', 'expires_in' => 5184000]);
            }
            if (str_contains($url, '/me/accounts')) {
                return Http::response(['data' => [['id' => '555666777', 'name' => 'Test Page']]]);
            }
            if (str_contains($url, '/me/messenger_profile')) {
                return Http::response(['data' => []]);
            }
            if (str_contains($url, 'subscribed_apps')) {
                return Http::response(['success' => true]);
            }
            if (preg_match('#/(\d+)$#', (string) parse_url($url, PHP_URL_PATH), $m)) {
                return Http::response(['access_token' => 'page-access-token', 'name' => 'Test Page', 'id' => $m[1]]);
            }

            return Http::response([]);
        });
    }

    protected function seedOAuthState(): string
    {
        $nonce = Str::random(40);
        $state = $nonce.'.'.hash_hmac('sha256', $nonce, (string) config('app.key'));
        Cache::put("tb_oauth:{$nonce}", ['workspace_id' => $this->workspace->id], now()->addMinutes(15));

        return $state;
    }

    public function test_oauth_callback_caches_pages_and_store_connects(): void
    {
        $this->fakeMetaOAuth();

        // Callback with a valid signed state.
        $callback = $this->get('/api/client/pages/callback?'.http_build_query([
            'code' => 'auth-code-123',
            'state' => $this->seedOAuthState(),
        ]));

        $callback->assertRedirect();
        $target = $callback->headers->get('Location');
        $this->assertStringStartsWith('https://bot.thundernexus.com/client/pages?connect=', $target);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $connectToken = $query['connect'];

        // Pending picker reads the cached pages (public).
        $pending = $this->getJson('/api/client/pages/pending?connect_token='.$connectToken);
        $pending->assertOk();
        $this->assertEquals('555666777', $pending->json('pages.0.page_id'));

        // Store finalizes: page token fetched, subscribed, profile pushed.
        // (The page already exists in this test's seed, so this exercises
        // the reconnect/update path and returns 200.)
        $stored = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->postJson('/api/client/pages', [
                'page_id' => '555666777',
                'connect_token' => $connectToken,
            ]);

        $stored->assertOk();
        $this->assertEquals('555666777', $stored->json('page.page_id'));
        $this->assertTrue($stored->json('webhook_subscribed'));

        $page = Page::where('page_id', '555666777')->first();
        $this->assertEquals($this->workspace->id, $page->workspace_id);
        $this->assertEquals('page-access-token', Crypt::decryptString($page->encrypted_token));
        $this->assertTrue((bool) $page->webhook_subscribed);
        $this->assertNotNull($this->workspace->fresh()->meta_user_token);

        // The connect token is single-use.
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->postJson('/api/client/pages', [
                'page_id' => '555666777',
                'connect_token' => $connectToken,
            ])
            ->assertStatus(410);

        // Client lists their pages.
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/pages')
            ->assertOk()
            ->assertJsonPath('pages.0.page_id', '555666777');
    }

    public function test_oauth_callback_rejects_bad_state(): void
    {
        $this->fakeMetaOAuth();

        $this->get('/api/client/pages/callback?'.http_build_query([
            'code' => 'auth-code-123',
            'state' => 'tampered.state',
        ]))->assertRedirect('https://bot.thundernexus.com/client/pages?connect_error='.urlencode('Invalid connect state.'));
    }

    // ------------------------------------- direct page connect (admin)

    private function fakeDirectGraph(string $pageId, array $info): void
    {
        Http::fake([
            "graph.facebook.com/v25.0/{$pageId}/subscribed_apps*" => Http::response(['success' => true], 200),
            "graph.facebook.com/v25.0/{$pageId}*" => Http::response($info, 200),
        ]);
    }

    public function test_admin_direct_page_store_validates_token_and_subscribes(): void
    {
        $this->fakeDirectGraph('999888777', ['id' => '999888777', 'name' => 'Direct Page']);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->postJson("/api/admin/workspaces/{$this->workspace->id}/pages", [
                'page_id' => '999888777',
                'page_token' => 'valid-direct-token',
            ]);

        $response->assertCreated();
        $page = Page::where('page_id', '999888777')->firstOrFail();
        $this->assertEquals('Direct Page', $page->name); // name pulled from Graph
        $this->assertTrue((bool) $page->webhook_subscribed); // subscribed like OAuth flow
        $this->assertEquals('valid-direct-token', Crypt::decryptString($page->encrypted_token));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'subscribed_apps'));
    }

    public function test_admin_direct_page_store_rejects_invalid_token(): void
    {
        Http::fake([
            'graph.facebook.com*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 400),
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->postJson("/api/admin/workspaces/{$this->workspace->id}/pages", [
                'page_id' => '999888777',
                'page_token' => 'bogus',
            ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('pages', ['page_id' => '999888777']);
    }

    public function test_admin_direct_page_store_rejects_wrong_page_token(): void
    {
        $this->fakeDirectGraph('999888777', ['id' => 'other-page-id', 'name' => 'Someone Else']);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->postJson("/api/admin/workspaces/{$this->workspace->id}/pages", [
                'page_id' => '999888777',
                'page_token' => 'token-for-other-page',
            ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('pages', ['page_id' => '999888777']);
    }

    public function test_admin_direct_page_update_rejects_bad_rotation_token(): void
    {
        Http::fake([
            'graph.facebook.com*' => Http::response(['error' => ['message' => 'Invalid OAuth access token.']], 400),
        ]);

        $oldEncrypted = $this->page->encrypted_token;

        $response = $this->withHeader('Authorization', 'Bearer '.$this->adminToken)
            ->putJson("/api/admin/workspaces/{$this->workspace->id}/pages/{$this->page->id}", [
                'page_token' => 'bogus-rotation',
            ]);

        $response->assertStatus(422);
        $this->assertEquals($oldEncrypted, $this->page->fresh()->encrypted_token);
    }

    // --------------------------------------------- catalog + kb validation

    public function test_product_source_catalog_validation_and_kb_normalization(): void
    {
        // Missing price → 422.
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->putJson('/api/client/product-source', [
                'config' => ['catalog' => [['name' => 'No price product']]],
            ])
            ->assertStatus(422);

        // Valid item without id → id auto-generated; existing config preserved.
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->putJson('/api/client/product-source', [
                'config' => ['catalog' => [
                    ['name' => 'Auto ID Product', 'price' => 250],
                ]],
            ])
            ->assertOk();

        $config = $this->source->fresh()->config;
        $this->assertStringStartsWith('p_', $config['catalog'][0]['id']);

        // Legacy {q, a} knowledge base is normalized, never wiped.
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->putJson('/api/client/product-source', [
                'knowledge_base' => [
                    ['q' => 'Delivery time?', 'a' => '2-3 days.'],
                    ['question' => 'Return policy?', 'answer' => '7 days.'],
                ],
            ])
            ->assertOk();

        $kb = $this->source->fresh()->knowledge_base;
        $this->assertEquals('Delivery time?', $kb[0]['question']);
        $this->assertEquals('2-3 days.', $kb[0]['answer']);
        $this->assertEquals('Return policy?', $kb[1]['question']);
    }

    // ------------------------------------------------------------- misc

    public function test_health_endpoint(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('db', 'ok');
    }

    public function test_onboarding_steps(): void
    {
        Http::fake(['openrouter.ai*' => Http::response(['data' => [['id' => 'x']]], 200)]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/onboarding');

        $response->assertOk();
        $steps = collect($response->json('steps'))->keyBy('key');
        $this->assertTrue($steps['ai_gateway']['done']); // gateway probe ok
        $this->assertTrue($steps['connect_page']['done']); // page exists
        $this->assertTrue($steps['add_products']['done']); // catalog has p1
        $this->assertTrue($steps['persona_faq']['done']); // persona set
        $this->assertEquals(6, $response->json('total'));
    }

    public function test_onboarding_ai_gateway_down_marks_step_incomplete(): void
    {
        Http::fake(['openrouter.ai*' => Http::response('gateway down', 502)]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/onboarding');

        $response->assertOk();
        $steps = collect($response->json('steps'))->keyBy('key');
        $this->assertFalse($steps['ai_gateway']['done']);
        // The rest of the checklist is unaffected by the gateway probe.
        $this->assertTrue($steps['connect_page']['done']);
    }

    public function test_settings_get_and_update(): void
    {
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->putJson('/api/client/settings', [
                'business_name' => 'Test Store Ltd',
                'handoff_notification_email' => 'owner@example.com',
            ])
            ->assertOk()
            ->assertJsonPath('settings.business_name', 'Test Store Ltd');

        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/settings')
            ->assertOk()
            ->assertJsonPath('settings.handoff_notification_email', 'owner@example.com');
    }

    // --------------------------------------- playground without a page (F4)

    public function test_playground_works_without_connected_page(): void
    {
        // A workspace with a product source but NO page: the playground
        // must not require a connected Facebook page.
        $ws = Workspace::create(['name' => 'Pageless Store', 'slug' => 'pageless-'.uniqid()]);
        $ws->productSources()->create([
            'name' => 'Catalog', 'type' => 'manual',
            'bot_persona' => 'Warm shop assistant.',
            'knowledge_base' => [],
        ]);
        $client = User::create([
            'name' => 'Client', 'email' => 'pageless@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $ws->id,
        ]);
        $token = $client->createToken('dashboard')->plainTextToken;

        $this->fakeMessengerStack(Http::sequence()
            ->push($this->openRouterText('Here are our featured products.')));

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/client/playground/chat', ['message' => 'Show me products']);

        $response->assertOk();
        $this->assertEquals('Here are our featured products.', $response->json('reply'));

        // Nothing persisted — no conversations, messages, orders.
        $this->assertEquals(0, Conversation::count());
        $this->assertEquals(0, Message::count());
        $this->assertEquals(0, Order::count());

        $this->assertNotNull($ws->fresh()->setting('playground_tested_at'));
    }

    public function test_playground_still_requires_a_product_source(): void
    {
        // No page AND no product source → 422, page is no longer the blocker.
        $ws = Workspace::create(['name' => 'Empty Store', 'slug' => 'empty-'.uniqid()]);
        $client = User::create([
            'name' => 'Client', 'email' => 'empty@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $ws->id,
        ]);
        $token = $client->createToken('dashboard')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/client/playground/chat', ['message' => 'hi'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Connect a product source before using the playground.');
    }
}
