<?php

namespace Tests\Feature;

use App\Jobs\SendCartReminder;
use App\Models\CartSession;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\CartTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CartTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;
    protected Conversation $conversation;
    protected string $clientToken;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');
        Config::set('messenger.graph_version', 'v25.0');

        $this->workspace = Workspace::create(['name' => 'Cart Store', 'slug' => 'cart-'.uniqid()]);
        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => 'p-'.uniqid(),
            'name' => 'Test Page',
            'encrypted_token' => \Illuminate\Support\Facades\Crypt::encryptString('fake-page-token'),
        ]);
        $this->conversation = Conversation::create([
            'page_id' => $this->page->id,
            'psid' => 'psid-'.uniqid(),
            'status' => 'bot',
            'last_customer_message_at' => now(),
        ]);

        Http::fake([
            'graph.facebook.com*/messages' => Http::response(['message_id' => 'mid.1'], 200),
            'graph.facebook.com*' => Http::response([], 200),
        ]);
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->clientToken);
    }

    public function test_touch_product_creates_session_and_dedupes(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        CartTracker::touchProduct($this->conversation, ['id' => 'p2', 'name' => 'Belt', 'price' => 500]);
        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);

        $session = CartSession::where('conversation_id', $this->conversation->id)->firstOrFail();
        $this->assertEquals('active', $session->status);
        $this->assertCount(2, $session->items);
        // Most recent first.
        $this->assertEquals('p1', $session->items[0]['id']);

        // Every touch schedules its own idempotent check.
        Queue::assertPushed(\App\Jobs\CheckCartAbandonment::class, 3);
    }

    public function test_idle_session_goes_abandoned_and_reminder_queued(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        $session = CartSession::firstOrFail();
        $session->update(['last_activity_at' => now()->subMinutes(61)]);

        (new \App\Jobs\CheckCartAbandonment($session->id))->handle();

        $this->assertEquals('abandoned', $session->fresh()->status);
        $this->assertNotNull($session->fresh()->abandoned_at);
        Queue::assertPushed(SendCartReminder::class, 1);
        // Second-reminder check scheduled.
        Queue::assertPushed(\App\Jobs\CheckCartAbandonment::class, 2);
    }

    public function test_recent_session_not_abandoned(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        $session = CartSession::firstOrFail();

        (new \App\Jobs\CheckCartAbandonment($session->id))->handle();

        $this->assertEquals('active', $session->fresh()->status);
        Queue::assertPushed(SendCartReminder::class, 0);
    }

    public function test_reminder_sends_within_window(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        $session = CartSession::firstOrFail();
        $session->update(['status' => 'abandoned', 'abandoned_at' => now()]);

        (new SendCartReminder($session->id))->handle();

        $this->assertEquals(1, $session->fresh()->reminders_sent);
        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/messages')
            && str_contains((string) ($request->data()['message']['text'] ?? ''), 'Watch')
        );
    }

    public function test_reminder_skipped_when_opted_out_or_outside_window(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        $session = CartSession::firstOrFail();
        $session->update(['status' => 'abandoned']);

        $this->conversation->update(['opted_out' => true]);
        (new SendCartReminder($session->id))->handle();
        $this->assertEquals(0, $session->fresh()->reminders_sent);

        $this->conversation->update(['opted_out' => false, 'last_customer_message_at' => now()->subDays(2)]);
        (new SendCartReminder($session->id))->handle();
        $this->assertEquals(0, $session->fresh()->reminders_sent);

        Http::assertNothingSent();
    }

    public function test_reminder_uses_custom_template(): void
    {
        Queue::fake();

        $this->workspace->updateSettings(['cart_recovery_message' => 'Still want {items}? 10% off today!']);

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        $session = CartSession::firstOrFail();
        $session->update(['status' => 'abandoned']);

        (new SendCartReminder($session->id))->handle();

        Http::assertSent(fn ($request) =>
            str_contains((string) ($request->data()['message']['text'] ?? ''), 'Still want Watch? 10% off today!')
        );
    }

    public function test_order_marks_session_recovered(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        $session = CartSession::firstOrFail();
        $session->update(['status' => 'abandoned']);

        CartTracker::markOrdered($this->conversation);

        $this->assertEquals('recovered', $session->fresh()->status);
    }

    public function test_carts_api_lists_and_reports_stats(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        $session = CartSession::firstOrFail();
        $session->update(['status' => 'abandoned']);

        $body = $this->auth()->getJson('/api/client/carts')->assertOk()->json();

        $this->assertEquals(1, $body['stats']['abandoned']);
        $this->assertEquals('Watch', $body['data'][0]['item_names']);
        $this->assertEquals('abandoned', $body['data'][0]['status']);
    }

    public function test_manual_remind_dispatches_job(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);
        $session = CartSession::firstOrFail();
        $session->update(['status' => 'abandoned']);

        $this->auth()->postJson("/api/client/carts/{$session->id}/remind")
            ->assertOk();

        Queue::assertPushed(SendCartReminder::class, 1);

        // Active carts can't be reminded.
        $session->update(['status' => 'active']);
        $this->auth()->postJson("/api/client/carts/{$session->id}/remind")
            ->assertStatus(422);
    }

    public function test_other_workspace_cannot_see_carts(): void
    {
        Queue::fake();

        CartTracker::touchProduct($this->conversation, ['id' => 'p1', 'name' => 'Watch', 'price' => 1500]);

        $other = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        $otherUser = User::create([
            'name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $other->id,
        ]);
        $otherToken = $otherUser->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        $body = $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->getJson('/api/client/carts')->assertOk()->json();

        $this->assertEquals(0, $body['stats']['abandoned']);
        $this->assertCount(0, $body['data']);
    }
}
