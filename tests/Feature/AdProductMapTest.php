<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\ChatCompletionsProvider;
use App\Services\ThunderBot\ContextBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Ad ref -> product mapping: the AI should know WHICH product was advertised,
 * via the merchant's ad_ref_product_map setting or a catalog name auto-match.
 */
class AdProductMapTest extends TestCase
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

        $this->workspace = Workspace::create(['name' => 'AdMap Store', 'slug' => 'admap-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'AdMap Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'AdMap Catalog',
            'config' => ['catalog' => [
                ['id' => 'p1', 'name' => 'Demo Backpack', 'price' => 1499],
                ['id' => 'p2', 'name' => 'Demo Ceramic Mug', 'price' => 349],
            ]],
            'bot_persona' => 'Test persona.',
        ]);

        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    protected function makeConversation(?string $ref, ?string $source): Conversation
    {
        return Conversation::create([
            'page_id' => $this->page->id,
            'psid' => 'psid-'.uniqid(),
            'status' => 'bot',
            'referral_ref' => $ref,
            'referral_source' => $source,
        ]);
    }

    protected function systemPrompt(Conversation $conv): string
    {
        $builder = new ContextBuilder($conv->fresh(), new ChatCompletionsProvider);
        $messages = $builder->build('pp');

        return $messages[0]['content'];
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->clientToken);
    }

    public function test_explicit_map_resolves_product_with_price(): void
    {
        $this->workspace->updateSettings(['ad_ref_product_map' => '{"eid-sale": "Demo Backpack"}']);
        $conv = $this->makeConversation('EID-SALE', 'ADS'); // case-insensitive key lookup

        $system = $this->systemPrompt($conv);

        $this->assertStringContainsString('=== ARRIVAL CONTEXT ===', $system);
        $this->assertStringContainsString('most likely: Demo Backpack', $system);
        $this->assertStringContainsString('1499', $system);
    }

    public function test_explicit_map_key_is_case_insensitive(): void
    {
        $this->workspace->updateSettings(['ad_ref_product_map' => '{"Mug-Ad": "Demo Ceramic Mug"}']);
        $conv = $this->makeConversation('mug-ad', 'ADS');

        $system = $this->systemPrompt($conv);

        $this->assertStringContainsString('most likely: Demo Ceramic Mug', $system);
        $this->assertStringContainsString('349', $system);
    }

    public function test_auto_match_fallback_resolves_from_catalog(): void
    {
        $conv = $this->makeConversation('backpack', 'ADS');

        $system = $this->systemPrompt($conv);

        $this->assertStringContainsString('most likely: Demo Backpack', $system);
        $this->assertStringContainsString('1499', $system);
    }

    public function test_unknown_ref_keeps_generic_line_without_crash(): void
    {
        $conv = $this->makeConversation('zzz-nope-123', 'ADS');

        $system = $this->systemPrompt($conv);

        $this->assertStringContainsString('=== ARRIVAL CONTEXT ===', $system);
        $this->assertStringNotContainsString('most likely:', $system);
    }

    public function test_no_ref_means_no_arrival_context(): void
    {
        $conv = $this->makeConversation(null, null);

        $system = $this->systemPrompt($conv);

        $this->assertStringNotContainsString('=== ARRIVAL CONTEXT ===', $system);
    }

    public function test_settings_api_accepts_valid_json_map(): void
    {
        $res = $this->auth()->putJson('/api/client/settings', [
            'ad_ref_product_map' => '{"eid-sale": "Demo Backpack"}',
        ]);

        $res->assertOk();
        $this->assertEquals(
            '{"eid-sale": "Demo Backpack"}',
            $this->workspace->fresh()->setting('ad_ref_product_map')
        );
    }

    public function test_settings_api_rejects_invalid_json(): void
    {
        $res = $this->auth()->putJson('/api/client/settings', [
            'ad_ref_product_map' => 'not-json{{{',
        ]);

        $res->assertStatus(422);
    }

    public function test_settings_api_rejects_json_array(): void
    {
        $res = $this->auth()->putJson('/api/client/settings', [
            'ad_ref_product_map' => '["a","b"]',
        ]);

        $res->assertStatus(422);
    }

    public function test_settings_api_clears_map_on_empty_string(): void
    {
        $this->workspace->updateSettings(['ad_ref_product_map' => '{"x": "y"}']);

        $res = $this->auth()->putJson('/api/client/settings', ['ad_ref_product_map' => '']);

        $res->assertOk();
        $this->assertNull($this->workspace->fresh()->setting('ad_ref_product_map'));
    }
}
