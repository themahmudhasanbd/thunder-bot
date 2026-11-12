<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramNotifierTest extends TestCase
{
    use RefreshDatabase;

    protected function makeWorkspace(array $settings = []): Workspace
    {
        return Workspace::create([
            'name' => 'TG WS',
            'slug' => 'tg-ws-' . uniqid(),
            'settings' => $settings,
        ]);
    }

    protected function authedClient(Workspace $workspace): array
    {
        $user = User::create([
            'name' => 'Demo',
            'email' => 'tg-demo-' . uniqid() . '@example.com',
            'password' => bcrypt('secret'),
            'workspace_id' => $workspace->id,
            'role' => 'client',
        ]);
        $token = $user->createToken('test')->plainTextToken;

        return ['Authorization' => 'Bearer ' . $token];
    }

    public function test_not_configured_without_token_or_chat(): void
    {
        $this->assertFalse(TelegramNotifier::configured($this->makeWorkspace()));
        $this->assertFalse(TelegramNotifier::configured($this->makeWorkspace([
            'telegram_bot_token' => Crypt::encryptString('tok'),
        ])));
    }

    public function test_configured_with_token_and_chat(): void
    {
        $ws = $this->makeWorkspace([
            'telegram_bot_token' => Crypt::encryptString('tok123'),
            'telegram_chat_id' => '999',
        ]);
        $this->assertTrue(TelegramNotifier::configured($ws));
        $this->assertSame('tok123', TelegramNotifier::botToken($ws));
    }

    public function test_send_posts_to_bot_api(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $ws = $this->makeWorkspace([
            'telegram_bot_token' => Crypt::encryptString('tok123'),
            'telegram_chat_id' => '999',
        ]);

        $this->assertTrue(TelegramNotifier::send($ws, 'hello'));

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'bottok123/sendMessage')
                && $request['chat_id'] === '999'
                && $request['text'] === 'hello';
        });
    }

    public function test_send_returns_false_when_unconfigured(): void
    {
        Http::fake();
        $this->assertFalse(TelegramNotifier::send($this->makeWorkspace(), 'hello'));
        Http::assertNothingSent();
    }

    public function test_send_never_throws_on_api_error(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 500)]);
        $ws = $this->makeWorkspace([
            'telegram_bot_token' => Crypt::encryptString('tok123'),
            'telegram_chat_id' => '999',
        ]);

        $this->assertFalse(TelegramNotifier::send($ws, 'hello'));
    }

    public function test_settings_update_encrypts_token(): void
    {
        $ws = $this->makeWorkspace();
        $headers = $this->authedClient($ws);

        $response = $this->putJson('/api/client/settings', [
            'telegram_bot_token' => 'secret-token',
            'telegram_chat_id' => '12345',
        ], $headers);

        $response->assertOk();
        // Token is stored encrypted, chat id in plain settings.
        $stored = $ws->fresh()->setting('telegram_bot_token');
        $this->assertNotSame('secret-token', $stored);
        $this->assertSame('secret-token', Crypt::decryptString($stored));
        $this->assertSame('12345', $ws->fresh()->setting('telegram_chat_id'));
        // API never leaks the raw token.
        $this->assertArrayNotHasKey('telegram_bot_token', $response->json('settings'));
        $this->assertTrue($response->json('settings.telegram_bot_token_set'));
    }

    public function test_telegram_test_endpoint_requires_config(): void
    {
        $ws = $this->makeWorkspace();
        $headers = $this->authedClient($ws);

        $this->postJson('/api/client/settings/telegram-test', [], $headers)->assertStatus(422);
    }

    public function test_telegram_test_endpoint_sends(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $ws = $this->makeWorkspace([
            'telegram_bot_token' => Crypt::encryptString('tok123'),
            'telegram_chat_id' => '999',
        ]);
        $headers = $this->authedClient($ws);

        $this->postJson('/api/client/settings/telegram-test', [], $headers)
            ->assertOk()
            ->assertJson(['ok' => true]);
    }
}
