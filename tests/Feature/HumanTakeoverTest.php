<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\ThunderBotBrain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class HumanTakeoverTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::create(['name' => 'HO WS', 'slug' => 'ho-ws-' . uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'HO Page',
            'encrypted_token' => Crypt::encryptString('fake-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
    }

    protected function makeConversation(): Conversation
    {
        return Conversation::create([
            'page_id' => $this->page->id,
            'psid' => '424242',
            'status' => 'bot',
        ]);
    }

    protected function echoPayload(string $mid, ?string $text): array
    {
        return [
            'entry' => [[
                'id' => '1116210354903332',
                'messaging' => [[
                    'sender' => ['id' => '1116210354903332'],
                    'recipient' => ['id' => '424242'],
                    'message' => array_filter([
                        'mid' => $mid,
                        'text' => $text,
                        'is_echo' => true,
                    ]),
                ]],
            ]],
        ];
    }

    public function test_own_echo_is_ignored(): void
    {
        $conv = $this->makeConversation();
        // Simulate a bot-sent message with a stored mid.
        $conv->messages()->create([
            'direction' => 'out',
            'sender' => 'bot',
            'body' => 'Hello from bot',
            'payload' => ['via' => 'send_api', 'kind' => 'text', 'mid' => 'mid.own123'],
        ]);

        (new ProcessMessengerEvent($this->echoPayload('mid.own123', 'Hello from bot')))
            ->handle(app(\App\Services\ThunderBot\ThunderBotBrain::class));

        $this->assertSame(1, $conv->messages()->count());
        $this->assertNull($conv->fresh()->human_active_until);
    }

    public function test_human_echo_pauses_ai_and_stores_message(): void
    {
        $conv = $this->makeConversation();

        (new ProcessMessengerEvent($this->echoPayload('mid.human999', 'Hi, this is Rahim from support')))
            ->handle(app(\App\Services\ThunderBot\ThunderBotBrain::class));

        $conv->refresh();
        $this->assertNotNull($conv->human_active_until);
        $this->assertTrue($conv->human_active_until->isFuture());
        $this->assertTrue($conv->humanActive());

        $humanMsg = $conv->messages()->where('sender', 'human')->first();
        $this->assertNotNull($humanMsg);
        $this->assertSame('Hi, this is Rahim from support', $humanMsg->body);
    }

    public function test_human_pause_minutes_setting_is_respected(): void
    {
        $this->workspace->updateSettings(['human_pause_minutes' => 5]);
        $conv = $this->makeConversation();

        (new ProcessMessengerEvent($this->echoPayload('mid.h2', 'hello')))
            ->handle(app(\App\Services\ThunderBot\ThunderBotBrain::class));

        $until = $conv->fresh()->human_active_until;
        $this->assertNotNull($until);
        // ~5 minutes in the future (allow a few seconds of drift).
        $this->assertTrue($until->diffInMinutes(now()) <= 5);
        $this->assertTrue($until->isFuture());
    }

    public function test_brain_stays_silent_while_human_active(): void
    {
        $conv = $this->makeConversation();
        $conv->update(['human_active_until' => now()->addMinutes(10)]);

        $brain = app(ThunderBotBrain::class);
        $ref = new \ReflectionMethod($brain, 'aiMustStaySilent');
        $this->assertTrue($ref->invoke($brain, $conv->fresh()));

        // Expired pause -> AI may speak again.
        $conv->update(['human_active_until' => now()->subMinute()]);
        $this->assertFalse($ref->invoke($brain, $conv->fresh()));
    }

    public function test_settings_api_accepts_ai_behaviour_fields(): void
    {
        $user = User::create([
            'name' => 'Demo',
            'email' => 'ho-' . uniqid() . '@example.com',
            'password' => bcrypt('secret'),
            'workspace_id' => $this->workspace->id,
            'role' => 'client',
        ]);
        $headers = ['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken];

        $this->putJson('/api/client/settings', [
            'reply_delay_seconds' => 45,
            'human_pause_minutes' => 60,
        ], $headers)->assertOk();

        $this->assertSame(45, $this->workspace->fresh()->setting('reply_delay_seconds'));
        $this->assertSame(60, $this->workspace->fresh()->setting('human_pause_minutes'));

        // Validation: out of range rejected.
        $this->putJson('/api/client/settings', ['reply_delay_seconds' => 9999], $headers)
            ->assertStatus(422);
    }
}
