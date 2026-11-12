<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\ThunderBotBrain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class UnifiedInboxTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Config::set('messenger.graph_version', 'v25.0');
        Config::set('messenger.app_secret', 'test-app-secret');

        $this->workspace = Workspace::create(['name' => 'Inbox Store', 'slug' => 'inbox-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => 'p-'.uniqid(),
            'instagram_id' => 'ig-'.uniqid(),
            'name' => 'Test Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);

        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'Catalog',
            'config' => ['catalog' => []],
        ]);

        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    protected function signedPost(array $payload)
    {
        $body = json_encode($payload);
        $sig = 'sha256='.hash_hmac('sha256', $body, 'test-app-secret');

        return $this->call('POST', '/webhooks/messenger', [], [], [],
            ['HTTP_X-Hub-Signature-256' => $sig, 'CONTENT_TYPE' => 'application/json'], $body);
    }

    public function test_instagram_webhook_tags_channel(): void
    {
        Queue::fake();

        $response = $this->signedPost([
            'object' => 'instagram',
            'entry' => [['id' => $this->page->instagram_id, 'messaging' => []]],
        ]);

        $response->assertStatus(200);
        Queue::assertPushed(ProcessMessengerEvent::class, function (ProcessMessengerEvent $job) {
            return ($job->payload['_channel'] ?? null) === 'instagram';
        });
    }

    public function test_messenger_webhook_tags_messenger_channel(): void
    {
        Queue::fake();

        $response = $this->signedPost([
            'object' => 'page',
            'entry' => [['id' => $this->page->page_id, 'messaging' => []]],
        ]);

        $response->assertStatus(200);
        Queue::assertPushed(ProcessMessengerEvent::class, function (ProcessMessengerEvent $job) {
            return ($job->payload['_channel'] ?? null) === 'messenger';
        });
    }

    public function test_instagram_message_creates_instagram_conversation_and_replies_via_ig_node(): void
    {
        Http::fake([
            'openrouter.ai*' => Http::response(['choices' => [['message' => ['content' => 'Hi from IG!']]]], 200),
            'graph.facebook.com*' => Http::response(['recipient_id' => 'x', 'message_id' => 'mid.1'], 200),
        ]);

        $payload = [
            'object' => 'instagram',
            '_channel' => 'instagram',
            'entry' => [[
                'id' => $this->page->instagram_id,
                'messaging' => [[
                    'sender' => ['id' => 'ig-user-1'],
                    'message' => ['mid' => 'ig-m1', 'text' => 'hello'],
                ]],
            ]],
        ];

        (new ProcessMessengerEvent($payload))->handle(app(ThunderBotBrain::class));

        $conv = Conversation::where('psid', 'ig-user-1')->firstOrFail();
        $this->assertEquals('instagram', $conv->channel);

        // The AI reply went through the IG business account node.
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/'.$this->page->instagram_id.'/messages');
        });
    }

    public function test_messenger_message_still_uses_page_node(): void
    {
        Http::fake([
            'openrouter.ai*' => Http::response(['choices' => [['message' => ['content' => 'Hi!']]]], 200),
            'graph.facebook.com*' => Http::response(['recipient_id' => 'x', 'message_id' => 'mid.1'], 200),
        ]);

        $payload = [
            'object' => 'page',
            '_channel' => 'messenger',
            'entry' => [[
                'id' => $this->page->page_id,
                'messaging' => [[
                    'sender' => ['id' => 'psid-1'],
                    'message' => ['mid' => 'm-1', 'text' => 'hello'],
                ]],
            ]],
        ];

        (new ProcessMessengerEvent($payload))->handle(app(ThunderBotBrain::class));

        $conv = Conversation::where('psid', 'psid-1')->firstOrFail();
        $this->assertEquals('messenger', $conv->channel);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/'.$this->page->page_id.'/messages');
        });
    }

    public function test_unknown_instagram_id_creates_nothing(): void
    {
        $payload = [
            'object' => 'instagram',
            '_channel' => 'instagram',
            'entry' => [[
                'id' => 'ig-unknown',
                'messaging' => [[
                    'sender' => ['id' => 'ig-user-9'],
                    'message' => ['mid' => 'ig-m9', 'text' => 'hello'],
                ]],
            ]],
        ];

        (new ProcessMessengerEvent($payload))->handle(app(ThunderBotBrain::class));

        $this->assertEquals(0, Conversation::count());
    }

    public function test_same_sender_id_on_both_channels_stays_separate(): void
    {
        Conversation::create([
            'page_id' => $this->page->id, 'psid' => 'user-1',
            'channel' => 'messenger', 'status' => 'bot',
        ]);
        Conversation::create([
            'page_id' => $this->page->id, 'psid' => 'user-1',
            'channel' => 'instagram', 'status' => 'bot',
        ]);

        $this->assertEquals(2, Conversation::where('psid', 'user-1')->count());
    }

    public function test_conversation_index_channel_filter(): void
    {
        Conversation::create([
            'page_id' => $this->page->id, 'psid' => 'a-1',
            'channel' => 'messenger', 'status' => 'bot', 'last_message_at' => now(),
        ]);
        Conversation::create([
            'page_id' => $this->page->id, 'psid' => 'b-1',
            'channel' => 'instagram', 'status' => 'bot', 'last_message_at' => now(),
        ]);

        $res = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/conversations?channel=instagram');

        $res->assertOk();
        $data = $res->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals('instagram', $data[0]['channel']);
        $this->assertEquals('b-1', $data[0]['psid']);
    }
}
