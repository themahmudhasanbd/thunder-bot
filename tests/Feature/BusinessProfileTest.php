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
 * Business profile: merchant details stored per workspace,
 * editable via settings API, and fed into the AI context
 * so the bot answers store questions from real data.
 */
class BusinessProfileTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Conversation $conversation;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');

        $this->workspace = Workspace::create(['name' => 'Profile Store', 'slug' => 'profile-'.uniqid()]);
        $page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '555666777',
            'name' => 'Profile Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        ProductSource::create([
            'workspace_id' => $this->workspace->id,
            'type' => 'manual',
            'name' => 'Profile Catalog',
            'config' => ['catalog' => []],
            'bot_persona' => 'Test persona.',
            'knowledge_base' => [],
        ]);
        $this->conversation = Conversation::create([
            'page_id' => $page->id, 'psid' => 'bp-1', 'status' => 'bot',
        ]);

        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    public function test_settings_api_round_trips_business_profile(): void
    {
        $profile = [
            'business_phone' => '01712345678',
            'business_address' => 'House 12, Road 5, Dhanmondi, Dhaka',
            'business_website' => 'https://example-shop.com',
            'business_hours' => 'Sat-Thu 10am-8pm',
            'delivery_policy' => 'Inside Dhaka ৳60 (24h), outside ৳120 (48-72h).',
            'payment_methods' => 'bKash, Nagad, COD',
        ];

        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->putJson('/api/client/settings', $profile)
            ->assertOk();

        $body = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/settings')
            ->assertOk()
            ->json('settings');

        foreach ($profile as $key => $value) {
            $this->assertEquals($value, $body[$key], "settings field {$key}");
        }
    }

    public function test_settings_api_rejects_overlong_profile_fields(): void
    {
        $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->putJson('/api/client/settings', ['business_phone' => str_repeat('1', 33)])
            ->assertStatus(422);
    }

    public function test_business_profile_appears_in_ai_context(): void
    {
        $this->workspace->updateSettings([
            'business_phone' => '01712345678',
            'business_address' => 'Dhanmondi, Dhaka',
            'delivery_policy' => 'Inside Dhaka ৳60.',
            'payment_methods' => 'bKash, COD',
        ]);

        $builder = new ContextBuilder($this->conversation->fresh(), new ChatCompletionsProvider);
        $system = $builder->build('where are you located?')[0]['content'];

        $this->assertStringContainsString('=== BUSINESS PROFILE', $system);
        $this->assertStringContainsString('Phone: 01712345678', $system);
        $this->assertStringContainsString('Address: Dhanmondi, Dhaka', $system);
        $this->assertStringContainsString('Delivery: Inside Dhaka ৳60.', $system);
        $this->assertStringContainsString('Payment methods: bKash, COD', $system);
        // Unset fields are omitted, not blank lines.
        $this->assertStringNotContainsString('Website:', $system);
        $this->assertStringNotContainsString('Hours:', $system);
    }

    public function test_business_profile_section_omitted_when_empty(): void
    {
        $builder = new ContextBuilder($this->conversation->fresh(), new ChatCompletionsProvider);
        $system = $builder->build('hi')[0]['content'];

        $this->assertStringNotContainsString('=== BUSINESS PROFILE', $system);
    }
}
