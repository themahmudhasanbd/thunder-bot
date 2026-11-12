<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

/**
 * Sales attribution analytics: conversation -> order funnel,
 * attributed revenue, and AI vs human performance split.
 */
class AttributionAnalyticsTest extends TestCase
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

        $this->workspace = Workspace::create(['name' => 'Attr Store', 'slug' => 'attr-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '555666777',
            'name' => 'Attr Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);
        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;
    }

    protected function conversation(string $psid): Conversation
    {
        return Conversation::create([
            'page_id' => $this->page->id, 'psid' => $psid, 'status' => 'bot',
            'created_at' => now()->subDays(2),
        ]);
    }

    protected function order(?string $convId, float $total): Order
    {
        return Order::create([
            'workspace_id' => $this->workspace->id,
            'conversation_id' => $convId,
            'customer_name' => 'N', 'customer_phone' => '01700000000',
            'items' => [], 'total' => $total, 'currency' => '৳',
            'created_at' => now()->subDay(),
        ]);
    }

    public function test_attribution_funnel_and_ai_vs_human(): void
    {
        // Conv A: AI-handled, ordered (bot reply + order).
        $a = $this->conversation('a');
        $a->messages()->create(['direction' => 'in', 'body' => 'price?', 'created_at' => now()->subDays(2)]);
        $a->messages()->create(['direction' => 'out', 'sender' => 'bot', 'body' => '৳1500', 'created_at' => now()->subDays(2)->addMinute()]);
        $this->order($a->id, 1500);

        // Conv B: human-touched, ordered (human reply + order).
        $b = $this->conversation('b');
        $b->messages()->create(['direction' => 'in', 'body' => 'discount?', 'created_at' => now()->subDays(2)]);
        $b->messages()->create(['direction' => 'out', 'sender' => 'human', 'body' => '10% off', 'created_at' => now()->subDays(2)->addMinute()]);
        $this->order($b->id, 2500);

        // Conv C: engaged but no order.
        $c = $this->conversation('c');
        $c->messages()->create(['direction' => 'in', 'body' => 'hi', 'created_at' => now()->subDays(2)]);
        $c->messages()->create(['direction' => 'out', 'sender' => 'bot', 'body' => 'hello', 'created_at' => now()->subDays(2)->addMinute()]);

        // Conv D: no reply at all (drop-off).
        $d = $this->conversation('d');
        $d->messages()->create(['direction' => 'in', 'body' => 'hello?', 'created_at' => now()->subDays(2)]);

        // Manual order with no conversation (unattributed).
        $this->order(null, 500);

        $body = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/analytics?range=7')
            ->assertOk()
            ->json();

        // Funnel: 4 started, 3 engaged (A/B/C), 2 ordered (A/B), 1 no-reply (D).
        $this->assertEquals(4, $body['funnel']['started']);
        $this->assertEquals(3, $body['funnel']['engaged']);
        $this->assertEquals(2, $body['funnel']['ordered']);
        $this->assertEquals(1, $body['funnel']['no_reply']);
        $this->assertEquals(0.75, (float) $body['funnel']['reply_rate']);
        $this->assertEquals(0.5, (float) $body['funnel']['conversion_rate']);

        // Attribution: 2 attributed orders (1500+2500), 1 unattributed (500).
        $this->assertEquals(2, $body['attribution']['attributed_orders']);
        $this->assertEquals(4000.0, (float) $body['attribution']['attributed_revenue']);
        $this->assertEquals(1, $body['attribution']['unattributed_orders']);
        $this->assertEquals(1500.0, (float) $body['attribution']['avg_order_value']); // 4500/3

        // AI vs human: A is AI-only, B is human-touched.
        $this->assertEquals(3, $body['ai_vs_human']['ai_only_conversations']);
        $this->assertEquals(1, $body['ai_vs_human']['human_touched_conversations']);
        $this->assertEquals(1, $body['ai_vs_human']['ai_orders']);
        $this->assertEquals(1500.0, (float) $body['ai_vs_human']['ai_revenue']);
        $this->assertEquals(1, $body['ai_vs_human']['human_orders']);
        $this->assertEquals(2500.0, (float) $body['ai_vs_human']['human_revenue']);

        // Orders per day covers the range.
        $this->assertCount(7, $body['orders_per_day']);
        $this->assertArrayHasKey('orders', $body['orders_per_day'][0]);
        $this->assertArrayHasKey('revenue', $body['orders_per_day'][0]);
    }

    public function test_handoff_notes_count_as_human_touched(): void
    {
        $conv = $this->conversation('h');
        $conv->messages()->create(['direction' => 'in', 'body' => 'help', 'created_at' => now()->subDays(2)]);
        $conv->messages()->create(['direction' => 'out', 'sender' => 'bot', 'body' => 'on it', 'created_at' => now()->subDays(2)->addMinute()]);
        $conv->update(['handoff_notes' => 'escalated']);
        $this->order($conv->id, 1000);

        $body = $this->withHeader('Authorization', 'Bearer '.$this->clientToken)
            ->getJson('/api/client/analytics?range=7')
            ->assertOk()
            ->json();

        $this->assertEquals(1, $body['ai_vs_human']['human_touched_conversations']);
        $this->assertEquals(0, $body['ai_vs_human']['ai_only_conversations']);
        $this->assertEquals(1, $body['ai_vs_human']['human_orders']);
        $this->assertEquals(1000.0, (float) $body['ai_vs_human']['human_revenue']);
    }
}
