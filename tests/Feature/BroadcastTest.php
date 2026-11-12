<?php

namespace Tests\Feature;

use App\Jobs\ProcessBroadcast;
use App\Jobs\SendBroadcastMessage;
use App\Models\Broadcast;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Broadcasts: segmented, 24h-window-compliant Messenger campaigns
 * with staggered sending and per-recipient tracking.
 */
class BroadcastTest extends TestCase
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

        $this->workspace = Workspace::create(['name' => 'BC Store', 'slug' => 'bc-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'BC Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'webhook_subscribed' => true,
            'bot_enabled' => true,
        ]);

        $client = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);
        $this->clientToken = $client->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        Http::fake([
            'graph.facebook.com*/messages' => Http::response(['message_id' => 'mid.1'], 200),
            'graph.facebook.com*' => Http::response([], 200),
        ]);
    }

    protected function conversation(string $psid, array $overrides = []): Conversation
    {
        return Conversation::create(array_merge([
            'page_id' => $this->page->id,
            'psid' => $psid,
            'status' => 'bot',
            'opted_out' => false,
            'last_customer_message_at' => now()->subHours(2),
        ], $overrides));
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->clientToken);
    }

    public function test_preview_counts_reachable_conversations(): void
    {
        $this->conversation('u1'); // reachable
        $this->conversation('u2', ['last_customer_message_at' => now()->subDays(2)]); // stale: out of 24h
        $this->conversation('u3', ['opted_out' => true]); // opted out

        $body = $this->auth()->postJson('/api/client/broadcasts/preview', [
            'page_id' => $this->page->id,
            'segment' => 'all',
        ])->assertOk()->json();

        $this->assertEquals(1, $body['reachable_count']);
    }

    public function test_segment_filters_ordered_vs_no_order(): void
    {
        $c1 = $this->conversation('o1');
        $this->conversation('o2');
        Order::create([
            'workspace_id' => $this->workspace->id,
            'conversation_id' => $c1->id,
            'customer_name' => 'N', 'customer_phone' => '017',
            'items' => [], 'total' => 100, 'currency' => '৳',
        ]);

        $ordered = $this->auth()->postJson('/api/client/broadcasts/preview', [
            'page_id' => $this->page->id, 'segment' => 'ordered',
        ])->assertOk()->json();
        $noOrder = $this->auth()->postJson('/api/client/broadcasts/preview', [
            'page_id' => $this->page->id, 'segment' => 'no_order',
        ])->assertOk()->json();

        $this->assertEquals(1, $ordered['reachable_count']);
        $this->assertEquals(1, $noOrder['reachable_count']);
    }

    public function test_create_and_send_broadcast_end_to_end(): void
    {
        Queue::fake();
        $this->conversation('s1');
        $this->conversation('s2');

        $body = $this->auth()->postJson('/api/client/broadcasts', [
            'name' => 'Eid Sale',
            'page_id' => $this->page->id,
            'segment' => 'all',
            'message' => 'Eid sale is live! 20% off everything.',
        ])->assertCreated()->json('broadcast');

        $broadcastId = $body['id'];

        // Run the fan-out + send jobs synchronously (no queue worker in tests).
        (new ProcessBroadcast($broadcastId))->handle();
        $broadcast = Broadcast::find($broadcastId);
        $this->assertEquals(2, $broadcast->total_recipients);
        $this->assertEquals('sending', $broadcast->status);

        foreach ($broadcast->recipients as $recipient) {
            (new SendBroadcastMessage($recipient->id))->handle();
        }

        $broadcast->refresh();
        $this->assertEquals(2, $broadcast->sent_count);
        $this->assertEquals(0, $broadcast->failed_count);
        $this->assertEquals('sent', $broadcast->status);

        Http::assertSentCount(2, fn ($request) =>
            str_contains($request->url(), '/1116210354903332/messages')
            && ($request->data()['message']['text'] ?? '') === 'Eid sale is live! 20% off everything.'
        );
    }

    public function test_unreachable_recipient_is_skipped_at_send_time(): void
    {
        Queue::fake();
        // Reachable at fan-out time, opts out before the send job runs.
        $conv = $this->conversation('s3');

        $body = $this->auth()->postJson('/api/client/broadcasts', [
            'name' => 'Flash',
            'page_id' => $this->page->id,
            'segment' => 'all',
            'message' => 'Flash sale!',
        ])->assertCreated()->json('broadcast');

        (new ProcessBroadcast($body['id']))->handle();
        $conv->update(['opted_out' => true]);

        $recipient = Broadcast::find($body['id'])->recipients()->firstOrFail();
        (new SendBroadcastMessage($recipient->id))->handle();

        $this->assertEquals('skipped', $recipient->fresh()->status);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/messages'));
    }

    public function test_cancel_stops_scheduled_broadcast(): void
    {
        Queue::fake();
        $body = $this->auth()->postJson('/api/client/broadcasts', [
            'name' => 'Later',
            'page_id' => $this->page->id,
            'segment' => 'all',
            'message' => 'Later message',
            'scheduled_at' => now()->addHour()->toDateTimeString(),
        ])->assertCreated()->json('broadcast');

        $this->assertEquals('scheduled', $body['status']);

        $this->auth()->postJson('/api/client/broadcasts/'.$body['id'].'/cancel')
            ->assertOk();

        $this->assertEquals('cancelled', Broadcast::find($body['id'])->status);

        // The (delayed) fan-out job must no-op on a cancelled broadcast.
        (new ProcessBroadcast($body['id']))->handle();
        $this->assertEquals(0, Broadcast::find($body['id'])->recipients()->count());
    }

    public function test_validation_rejects_bad_segment_and_long_message(): void
    {
        $this->auth()->postJson('/api/client/broadcasts', [
            'name' => 'Bad',
            'page_id' => $this->page->id,
            'segment' => 'everyone_ever',
            'message' => 'hi',
        ])->assertStatus(422);

        $this->auth()->postJson('/api/client/broadcasts', [
            'name' => 'Bad',
            'page_id' => $this->page->id,
            'segment' => 'all',
            'message' => str_repeat('x', 2001),
        ])->assertStatus(422);
    }

    public function test_other_workspace_cannot_access_broadcast(): void
    {
        $other = Workspace::create(['name' => 'Other', 'slug' => 'other-'.uniqid()]);
        $otherUser = User::create([
            'name' => 'Other', 'email' => 'other@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $other->id,
        ]);
        $otherToken = $otherUser->createToken('t', expiresAt: now()->addDay())->plainTextToken;

        $broadcast = Broadcast::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => $this->page->id,
            'name' => 'Secret', 'message' => 'hi', 'segment' => 'all',
            'status' => 'draft',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$otherToken)
            ->getJson('/api/client/broadcasts/'.$broadcast->id)
            ->assertNotFound();
    }
}
