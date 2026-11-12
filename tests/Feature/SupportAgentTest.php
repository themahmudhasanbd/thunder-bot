<?php

namespace Tests\Feature;

use App\Models\AiUsageLog;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * In-dashboard AI support agent: workspace-scoped answers, throttling,
 * graceful AI failure, and usage logging.
 */
class SupportAgentTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');

        $this->workspace = Workspace::create(['name' => 'Acme Store', 'slug' => 'acme-'.uniqid()]);
        Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => 'pg-'.uniqid(),
            'name' => 'Acme Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'Acme Catalog',
            'config' => ['catalog' => [
                ['id' => 'p1', 'name' => 'Widget', 'price' => 500],
            ]],
        ]);

        $client = User::create([
            'name' => 'Client', 'email' => 'c-'.uniqid().'@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        Http::fake([
            'openrouter.ai*' => Http::response([
                'model' => 'test-model',
                'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 90, 'total_tokens' => 990],
                'choices' => [['message' => ['content' => 'Add products in /client/product-source.']]],
            ], 200),
        ]);
    }

    protected function postChat(string $token, array $payload)
    {
        return $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/client/support-agent/chat', $payload);
    }

    public function test_support_chat_returns_reply_and_logs_usage(): void
    {
        $res = $this->postChat($this->clientToken, ['message' => 'How do I add products?'])
            ->assertOk()
            ->json();

        $this->assertSame('Add products in /client/product-source.', $res['reply']);

        $log = AiUsageLog::where('workspace_id', $this->workspace->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('support', $log->kind);
        $this->assertSame(990, $log->total_tokens);
        $this->assertNull($log->conversation_id);
    }

    public function test_support_chat_context_is_workspace_scoped(): void
    {
        $other = Workspace::create(['name' => 'Rival Store', 'slug' => 'rival-'.uniqid()]);
        Page::create([
            'workspace_id' => $other->id,
            'page_id' => 'pg-'.uniqid(),
            'name' => 'Rival Secret Page',
            'encrypted_token' => Crypt::encryptString('fake'),
            'bot_enabled' => true,
        ]);

        $this->postChat($this->clientToken, ['message' => 'What pages do I have?'])->assertOk();

        Http::assertSent(function ($request) {
            $body = $request->data();
            $system = $body['messages'][0]['content'] ?? '';
            return str_contains($system, 'Acme Store')
                && str_contains($system, 'Acme Page')
                && !str_contains($system, 'Rival Store')
                && !str_contains($system, 'Rival Secret Page')
                && !str_contains($system, 'fake-page-token');
        });
    }

    public function test_support_chat_requires_auth(): void
    {
        $this->postJson('/api/client/support-agent/chat', ['message' => 'hi'])
            ->assertUnauthorized();
    }

    public function test_support_chat_validates_message(): void
    {
        $this->postChat($this->clientToken, ['message' => ''])
            ->assertStatus(422);
    }

    public function test_support_chat_throttled(): void
    {
        // The throttle bucket is shared by IP across this test class, so
        // assert behavior (200s then a 429) instead of exact hit counts.
        $got200 = false;
        $got429 = false;
        for ($i = 0; $i < 40; $i++) {
            $status = $this->postChat($this->clientToken, ['message' => "q$i"])->getStatusCode();
            if ($status === 200) {
                $got200 = true;
            } elseif ($status === 429) {
                $got429 = true;
                break;
            }
        }
        $this->assertTrue($got200, 'expected some requests to succeed');
        $this->assertTrue($got429, 'expected the endpoint to throttle repeated requests');
    }

    public function test_support_chat_handles_provider_failure(): void
    {
        $throwing = new class implements \App\Services\ThunderBot\AiProvider {
            public function chat(array $messages, array $tools, array $options = []): \App\Services\ThunderBot\AiResult
            {
                throw new \RuntimeException('boom');
            }
        };

        $result = (new \App\Services\ThunderBot\SupportAgentService($throwing))
            ->chat($this->workspace, 'hello');

        $this->assertStringContainsString('try again', strtolower($result['reply']));
    }
}
