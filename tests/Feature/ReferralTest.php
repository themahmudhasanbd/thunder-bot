<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\ChatCompletionsProvider;
use App\Services\ThunderBot\ContextBuilder;
use App\Services\ThunderBot\ThunderBotBrain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Ad-context awareness: Messenger referral (m.me ?ref=..., ad clicks)
 * is stored on the conversation and fed to the AI so "what's the price
 * of this?" resolves against the advertised item.
 */
class ReferralTest extends TestCase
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
        Config::set('messenger.app_secret', 'test-app-secret');

        $this->workspace = Workspace::create(['name' => 'Ref Store', 'slug' => 'ref-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'Ref Page',
            'encrypted_token' => Crypt::encryptString('fake-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'Ref Catalog',
            'config' => ['catalog' => []],
            'bot_persona' => 'Test persona.',
            'knowledge_base' => [],
        ]);

        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    protected function referralPayload(string $psid, array $referral): array
    {
        return [
            'entry' => [[
                'id' => '1116210354903332',
                'messaging' => [[
                    'sender' => ['id' => $psid],
                    'recipient' => ['id' => '1116210354903332'],
                    'referral' => $referral,
                ]],
            ]],
        ];
    }

    protected function dispatch(array $payload): void
    {
        (new ProcessMessengerEvent($payload))->handle(app(ThunderBotBrain::class));
    }

    public function test_messaging_referral_is_stored_without_ai_reply(): void
    {
        $this->dispatch($this->referralPayload('9001', [
            'ref' => 'summer_sale_2026',
            'source' => 'ADS',
            'type' => 'OPEN_THREAD',
            'ad_id' => '123456',
        ]));

        $conv = Conversation::where('psid', '9001')->firstOrFail();
        $this->assertEquals('summer_sale_2026', $conv->referral_ref);
        $this->assertEquals('ADS', $conv->referral_source);
        // A pure referral is not a message — nothing for the AI to answer.
        $this->assertSame(0, $conv->messages()->count());
    }

    public function test_first_referral_wins(): void
    {
        $this->dispatch($this->referralPayload('9002', ['ref' => 'first_ad', 'source' => 'ADS']));
        $this->dispatch($this->referralPayload('9002', ['ref' => 'second_ad', 'source' => 'ADS']));

        $conv = Conversation::where('psid', '9002')->firstOrFail();
        $this->assertEquals('first_ad', $conv->referral_ref);
    }

    public function test_referral_without_ref_is_ignored(): void
    {
        $this->dispatch($this->referralPayload('9003', ['source' => 'ADS']));

        $conv = Conversation::where('psid', '9003')->firstOrFail();
        $this->assertNull($conv->referral_ref);
        $this->assertEquals('ADS', $conv->referral_source);
    }

    public function test_arrival_context_appears_in_ai_prompt(): void
    {
        $conv = Conversation::create([
            'page_id' => $this->page->id, 'psid' => '9004', 'status' => 'bot',
            'referral_ref' => 'eid_collection',
            'referral_source' => 'ADS',
        ]);

        $system = (new ContextBuilder($conv->fresh(), new ChatCompletionsProvider))
            ->build('what is the price of this?')[0]['content'];

        $this->assertStringContainsString('=== ARRIVAL CONTEXT ===', $system);
        $this->assertStringContainsString('a Facebook/Instagram ad', $system);
        $this->assertStringContainsString('ref: eid_collection', $system);
    }

    public function test_arrival_context_omitted_without_referral(): void
    {
        $conv = Conversation::create([
            'page_id' => $this->page->id, 'psid' => '9005', 'status' => 'bot',
        ]);

        $system = (new ContextBuilder($conv->fresh(), new ChatCompletionsProvider))
            ->build('hi')[0]['content'];

        $this->assertStringNotContainsString('=== ARRIVAL CONTEXT ===', $system);
    }

    public function test_conversation_api_exposes_referral(): void
    {
        $conv = Conversation::create([
            'page_id' => $this->page->id, 'psid' => '9006', 'status' => 'bot',
            'referral_ref' => 'campaign_x', 'referral_source' => 'SHORTLINK',
        ]);

        $body = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/conversations/'.$conv->id)
            ->assertOk()
            ->json('conversation');

        $this->assertEquals('campaign_x', $body['referral_ref']);
        $this->assertEquals('SHORTLINK', $body['referral_source']);
    }
}
