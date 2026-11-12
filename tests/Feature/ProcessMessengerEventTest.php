<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProcessMessengerEventTest extends TestCase
{
    use RefreshDatabase;

    protected Page $page;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Config::set('messenger.ai_model', 'openai/gpt-4o-mini');
        Config::set('messenger.graph_version', 'v25.0');

        $workspace = Workspace::create(['name' => 'Test Workspace', 'slug' => 'test-ws']);
        $this->page = Page::create([
            'workspace_id' => $workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
        // Generic manual-catalog source — the pipeline must work with ANY
        // registered adapter type, not just one client's backend.
        ProductSource::create([
            'workspace_id' => $workspace->id,
            'type' => 'manual',
            'name' => 'Test Store',
            'config' => ['catalog' => [
                [
                    'id' => 'p1', 'name' => 'Test Backpack', 'price' => 1500,
                    'original_price' => 2000, 'currency' => '৳', 'category' => 'Bags',
                    'brand' => 'Test', 'image_url' => 'https://example.com/p1.webp', 'stock' => 5,
                ],
                [
                    'id' => 'p2', 'name' => 'Test Mug', 'price' => 349,
                    'currency' => '৳', 'category' => 'Home',
                    'brand' => 'Test', 'stock' => 20,
                ],
            ]],
            'bot_persona' => 'Test persona: warm shop assistant.',
        ]);
    }

    /**
     * Fake graph + the given OpenRouter stub. The manual adapter makes no
     * HTTP calls, so no client backend needs faking.
     * NOTE: Http::fake() does not override an already-registered pattern,
     * so each test registers its own complete fake exactly once.
     */
    protected function fakeHttp($openRouterStub): void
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

    protected function inboundPayload(array $messaging): array
    {
        return [
            'object' => 'page',
            'entry' => [[
                'id' => '1116210354903332',
                'messaging' => $messaging,
            ]],
        ];
    }

    public function test_text_message_runs_ai_pipeline_and_sends_reply(): void
    {
        $this->fakeHttp(Http::sequence()
            ->push($this->openRouterToolCall('search_products', ['query' => 'bags', 'limit' => 5]))
            ->push($this->openRouterText('Here is a great backpack for you:')));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'message' => ['mid' => 'm1', 'text' => 'show me bags'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertNotNull($conversation);
        $this->assertEquals(1, $conversation->messages()->where('direction', 'in')->count());
        $this->assertTrue($conversation->messages()->where('direction', 'out')->exists());

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'graph.facebook.com/v25.0/1116210354903332/messages');
        });
        // The product carousel should have been sent for the search results.
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'graph.facebook.com')
                && str_contains((string) $request->body(), 'generic');
        });
    }

    public function test_duplicate_mid_is_ignored(): void
    {
        $this->fakeHttp(Http::sequence()
            ->push($this->openRouterToolCall('search_products', ['query' => 'bags', 'limit' => 5]))
            ->push($this->openRouterText('Hello!')));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'message' => ['mid' => 'm1', 'text' => 'hello'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);
        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertEquals(1, $conversation->messages()->where('direction', 'in')->count());
        $this->assertEquals(1, $conversation->messages()->where('direction', 'out')->where('payload->kind', 'text')->count());
    }

    public function test_postback_buy_triggers_ai_order_flow(): void
    {
        $this->fakeHttp(Http::sequence()
            ->push($this->openRouterText('Great choice! What is your name?')));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'postback' => ['title' => 'Buy Now', 'payload' => 'buy_p1'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertNotNull($conversation);
        $outbound = $conversation->messages()->where('direction', 'out')->first();
        $this->assertNotNull($outbound);
        $this->assertStringContainsString('name', strtolower($outbound->body));
    }

    public function test_postback_details_uses_adapter_product(): void
    {
        $this->fakeHttp(Http::sequence()); // no AI call needed for details postback

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'postback' => ['title' => 'Details', 'payload' => 'details_p1'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertNotNull($conversation);
        // Carousel + detail text for the manual-catalog product.
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'graph.facebook.com')
                && str_contains((string) $request->body(), 'Test Backpack');
        });
    }

    public function test_human_handoff_silences_bot(): void
    {
        Http::preventStrayRequests();

        $conversation = Conversation::create([
            'page_id' => $this->page->id,
            'psid' => '999',
            'status' => 'human',
        ]);

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'message' => ['mid' => 'm2', 'text' => 'hello?'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        // Inbound stored, but no outbound reply while handed off.
        $this->assertEquals(1, $conversation->messages()->where('direction', 'in')->count());
        $this->assertEquals(0, $conversation->messages()->where('direction', 'out')->count());
    }

    public function test_unknown_page_is_ignored(): void
    {
        Http::preventStrayRequests();

        $payload = [
            'object' => 'page',
            'entry' => [[
                'id' => '0000000000000000',
                'messaging' => [[
                    'sender' => ['id' => '999'],
                    'message' => ['mid' => 'm1', 'text' => 'hello'],
                ]],
            ]],
        ];

        ProcessMessengerEvent::dispatchSync($payload);

        $this->assertEquals(0, Conversation::count());
    }

    public function test_handoff_tool_stores_notes_snapshot(): void
    {
        $this->fakeHttp(Http::sequence()
            ->push($this->openRouterToolCall('handoff_to_human', ['reason' => 'angry customer']))
            ->push($this->openRouterText('Connecting you to our team.')));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'message' => ['mid' => 'm9', 'text' => 'I want to speak to a human, this is ridiculous'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertEquals('human', $conversation->status);
        $this->assertStringContainsString('angry customer', $conversation->handoff_notes);
        $this->assertStringContainsString('ridiculous', $conversation->handoff_notes);
    }

    public function test_order_creation_sends_receipt_template(): void
    {
        $this->fakeHttp(Http::sequence()
            ->push($this->openRouterToolCall('create_order', [
                'items' => [['product_id' => 'p1', 'qty' => 1]],
                'customer' => ['name' => 'Rahim Uddin', 'phone' => '01712345678', 'address' => 'House 5, Road 2, Dhanmondi, Dhaka'],
            ]))
            ->push($this->openRouterText('Your order has been placed!')));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'message' => ['mid' => 'm-ord-1', 'text' => 'order the backpack'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->firstOrFail();
        $receipt = $conversation->messages()->where('direction', 'out')
            ->get()
            ->first(fn ($m) => ($m->payload['kind'] ?? null) === 'receipt');
        $this->assertNotNull($receipt, 'Expected a receipt message to be persisted');
        $this->assertStringStartsWith('TB-', (string) ($receipt->payload['order_number'] ?? ''));

        Http::assertSent(function ($request) {
            $data = $request->data();
            $payload = $data['message']['attachment']['payload'] ?? null;

            return ($payload['template_type'] ?? null) === 'receipt'
                && ($payload['currency'] ?? null) === 'BDT'
                && ($payload['payment_method'] ?? null) === 'Cash on Delivery'
                && (float) ($payload['summary']['total_cost'] ?? 0) === 1500.0;
        });
    }

    public function test_take_thread_control_marks_conversation_human(): void
    {
        $this->fakeHttp(Http::response($this->openRouterText('must not be used'), 200));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'take_thread_control' => ['previous_owner_app_id' => 263902037430900, 'metadata' => 'inbox'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertNotNull($conversation);
        $this->assertSame('human', $conversation->status);
        $this->assertSame(0, $conversation->messages()->where('direction', 'out')->count());
    }

    public function test_pass_thread_control_returns_conversation_to_bot(): void
    {
        $this->page->conversations()->create(['psid' => '999', 'status' => 'human']);
        $this->fakeHttp(Http::response($this->openRouterText('must not be used'), 200));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'pass_thread_control' => ['new_owner_app_id' => 123, 'metadata' => 'done'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $this->assertSame('bot', Conversation::where('psid', '999')->first()->status);
    }

    public function test_standby_customer_message_is_recorded_without_reply(): void
    {
        $this->fakeHttp(Http::response($this->openRouterText('must not be used'), 200));

        $payload = [
            'object' => 'page',
            'entry' => [[
                'id' => '1116210354903332',
                'standby' => [[
                    'sender' => ['id' => '999'],
                    'recipient' => ['id' => '1116210354903332'],
                    'timestamp' => now()->getTimestampMs(),
                    'message' => ['mid' => 'sb-1', 'text' => 'any update on my order?'],
                ]],
            ]],
        ];

        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertNotNull($conversation);
        $this->assertSame('human', $conversation->status);
        $this->assertSame(1, $conversation->messages()->where('direction', 'in')->count());
        $this->assertSame(0, $conversation->messages()->where('direction', 'out')->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'openrouter'));
    }

    public function test_handoff_tool_passes_thread_control_to_page_inbox(): void
    {
        $this->fakeHttp(Http::sequence()
            ->push($this->openRouterToolCall('handoff_to_human', ['reason' => 'needs a person']))
            ->push($this->openRouterText('Connecting you to our team now.')));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '999'],
            'message' => ['mid' => 'm-ho-1', 'text' => 'let me talk to a person'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $conversation = Conversation::where('psid', '999')->first();
        $this->assertNotNull($conversation);
        $this->assertSame('human', $conversation->status);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'pass_thread_control')
            && (int) ($request->data()['target_app_id'] ?? 0) === 263902037430900);
    }

    public function test_own_message_echo_is_ignored(): void
    {
        $this->fakeHttp(Http::response($this->openRouterText('must not be used'), 200));

        $payload = $this->inboundPayload([[
            'sender' => ['id' => '1116210354903332'],
            'recipient' => ['id' => '999'],
            'timestamp' => now()->getTimestampMs(),
            'message' => ['mid' => 'echo-1', 'is_echo' => true, 'text' => 'our own reply text'],
        ]]);

        ProcessMessengerEvent::dispatchSync($payload);

        $this->assertSame(0, Conversation::count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'openrouter'));
    }
}
