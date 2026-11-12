<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use App\Models\AiUsageLog;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductImageMatch;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\AiUsageTracker;
use App\Services\ThunderBot\ChatCompletionsProvider;
use App\Services\ThunderBot\ProductImageMatcher;
use App\Services\ThunderBot\ThunderBotBrain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Per-client AI usage analytics: token capture at every provider call,
 * cost estimation, and the workspace-scoped usage endpoint.
 */
class AiUsageAnalyticsTest extends TestCase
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
        Config::set('messenger.ai_model', 'openai/gpt-4o-mini');
        Config::set('messenger.ai_vision_model', 'auto/best-vision');
        Config::set('messenger.graph_version', 'v25.0');
        Config::set('messenger.ai_pricing', [
            'default' => ['input' => 0.50, 'output' => 1.50],
            'openai/gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60],
        ]);

        $this->workspace = Workspace::create(['name' => 'Usage Store', 'slug' => 'usage-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => 'usage-'.uniqid(),
            'name' => 'Usage Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);

        $client = User::create([
            'name' => 'Client', 'email' => 'client-'.uniqid().'@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    protected function aiFake(array $usage): void
    {
        Http::fake([
            'openrouter.ai*' => Http::response([
                'model' => 'openai/gpt-4o-mini',
                'usage' => $usage,
                'choices' => [['message' => ['content' => 'Hello there', 'tool_calls' => []]]],
            ], 200),
            'graph.facebook.com*' => Http::response(['recipient_id' => 'x', 'message_id' => 'mid.1'], 200),
        ]);
    }

    public function test_provider_captures_usage_and_model(): void
    {
        $this->aiFake(['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120]);

        $result = (new ChatCompletionsProvider())->chat(
            [['role' => 'user', 'content' => 'hi']], []
        );

        $this->assertSame('openai/gpt-4o-mini', $result->model);
        $this->assertSame(100, $result->usage['prompt_tokens']);
        $this->assertSame(20, $result->usage['completion_tokens']);
        $this->assertSame(120, $result->usage['total_tokens']);
    }

    public function test_tracker_cost_math(): void
    {
        // 1M prompt @0.15 + 1M completion @0.60 = 0.75
        $this->assertEquals(0.75, AiUsageTracker::costFor('openai/gpt-4o-mini', 1_000_000, 1_000_000));
        // Unknown model falls back to default pricing.
        $this->assertEquals(2.0, AiUsageTracker::costFor('mystery/model', 1_000_000, 1_000_000));
        $this->assertEquals(0.0, AiUsageTracker::costFor('openai/gpt-4o-mini', 0, 0));
    }

    public function test_brain_logs_chat_usage_on_live_reply(): void
    {
        $this->aiFake(['prompt_tokens' => 500, 'completion_tokens' => 50, 'total_tokens' => 550]);

        $conv = Conversation::create([
            'page_id' => $this->page->id,
            'psid' => 'u-'.uniqid(),
            'status' => 'bot',
            'last_customer_message_at' => now(),
        ]);

        (new ProcessMessengerEvent([
            'entry' => [[
                'id' => $this->page->page_id,
                'messaging' => [[
                    'sender' => ['id' => $conv->psid],
                    'recipient' => ['id' => $this->page->page_id],
                    'timestamp' => now()->valueOf(),
                    'message' => ['mid' => 'mid-'.uniqid(), 'text' => 'hello'],
                ]],
            ]],
        ]))->handle(app(ThunderBotBrain::class));

        $log = AiUsageLog::where('workspace_id', $this->workspace->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('chat', $log->kind);
        $this->assertSame($conv->id, $log->conversation_id);
        $this->assertSame(500, $log->prompt_tokens);
        $this->assertSame(50, $log->completion_tokens);
        // 500/1M*0.15 + 50/1M*0.60 = 0.000105
        $this->assertEquals(0.000105, $log->estimated_cost_usd);
    }

    public function test_vision_match_logs_usage(): void
    {
        Storage::fake('public');

        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'Catalog',
            'config' => ['catalog' => [
                ['id' => 'w1', 'name' => 'Leather Wallet', 'price' => 899, 'category' => 'Accessories'],
            ]],
        ]);

        $conv = Conversation::create([
            'page_id' => $this->page->id,
            'psid' => 'psid-'.uniqid(),
            'status' => 'bot',
            'last_customer_message_at' => now(),
        ]);

        $path = 'chat-images/'.$this->workspace->id.'/test.png';
        Storage::disk('public')->put($path, 'fakepng');
        $match = ProductImageMatch::create([
            'workspace_id' => $this->workspace->id,
            'conversation_id' => $conv->id,
            'image_path' => $path,
            'image_url' => 'http://localhost/storage/'.$path,
            'status' => 'pending',
        ]);

        Http::fake([
            'openrouter.ai*' => Http::response([
                'model' => 'auto/best-vision',
                'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 40, 'total_tokens' => 1040],
                'choices' => [['message' => ['content' => '{"description":"leather wallet","attributes":[]}']]],
            ], 200),
        ]);

        (new ProductImageMatcher())->match($match, 'data:image/png;base64,ZmFrZXBuZw==');

        $this->assertEquals('matched', $match->fresh()->status);
        $log = AiUsageLog::where('workspace_id', $this->workspace->id)->where('kind', 'vision')->first();
        $this->assertNotNull($log);
        $this->assertSame(1040, $log->total_tokens);
        $this->assertSame('auto/best-vision', $log->model);
    }

    public function test_usage_endpoint_is_workspace_scoped(): void
    {
        $other = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);

        AiUsageLog::create([
            'workspace_id' => $this->workspace->id, 'kind' => 'chat', 'model' => 'm1',
            'prompt_tokens' => 1000, 'completion_tokens' => 200, 'total_tokens' => 1200,
            'estimated_cost_usd' => 0.01,
        ]);
        AiUsageLog::create([
            'workspace_id' => $other->id, 'kind' => 'chat', 'model' => 'm1',
            'prompt_tokens' => 99999, 'completion_tokens' => 99999, 'total_tokens' => 199998,
            'estimated_cost_usd' => 9.99,
        ]);

        Conversation::create([
            'page_id' => $this->page->id, 'psid' => 'u-'.uniqid(), 'status' => 'bot',
        ]);

        $res = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/analytics/usage?range=30')
            ->assertOk()
            ->json();

        $this->assertSame(1200, $res['totals']['total_tokens']);
        $this->assertSame(1000, $res['totals']['prompt_tokens']);
        $this->assertEquals(0.01, $res['totals']['estimated_cost_usd']);
        $this->assertSame(1, $res['totals']['ai_calls']);
        $this->assertSame(1, $res['totals']['conversations']);
        // cost per conversation = 0.01 / 1 conversation
        $this->assertEquals(0.01, $res['totals']['cost_per_conversation_usd']);
        $this->assertCount(1, $res['by_model']);
        $this->assertSame('m1', $res['by_model'][0]['model']);
        $this->assertNotEmpty($res['per_day']);
    }

    public function test_tracker_ignores_missing_usage_and_workspace(): void
    {
        AiUsageTracker::log(null, null, 'm', ['prompt_tokens' => 10, 'total_tokens' => 10], 'chat');
        AiUsageTracker::log($this->workspace->id, null, 'm', null, 'chat');
        AiUsageTracker::log($this->workspace->id, null, 'm', ['prompt_tokens' => 0, 'total_tokens' => 0], 'chat');

        $this->assertSame(0, AiUsageLog::count());
    }
}
