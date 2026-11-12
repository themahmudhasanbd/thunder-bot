<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use App\Jobs\SendDripStep;
use App\Models\Conversation;
use App\Models\DripEnrollment;
use App\Models\DripSequence;
use App\Models\KeywordTrigger;
use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\ThunderBotBrain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Keyword triggers: instant canned replies + drip enrollment.
 * Drip sequences: timed follow-ups with 24h-window compliance
 * and cancel-on-reply.
 */
class KeywordDripTest extends TestCase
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

        $this->workspace = Workspace::create(['name' => 'KD Store', 'slug' => 'kd-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => '1116210354903332',
            'name' => 'KD Page',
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
            'openrouter.ai*' => Http::response([
                'choices' => [['message' => ['content' => 'AI reply', 'tool_calls' => []]]],
            ], 200),
        ]);
    }

    protected function auth()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->clientToken);
    }

    protected function conversation(string $psid = 'u1'): Conversation
    {
        return Conversation::create([
            'page_id' => $this->page->id,
            'psid' => $psid,
            'status' => 'bot',
            'opted_out' => false,
            'last_customer_message_at' => now(),
        ]);
    }

    /** Simulate an inbound customer text through the real event job. */
    protected function inbound(Conversation $conversation, string $text): void
    {
        $job = new ProcessMessengerEvent([
            'entry' => [[
                'id' => $this->page->page_id,
                'messaging' => [[
                    'sender' => ['id' => $conversation->psid],
                    'recipient' => ['id' => $this->page->page_id],
                    'timestamp' => now()->valueOf(),
                    'message' => ['mid' => 'mid-'.uniqid(), 'text' => $text],
                ]],
            ]],
        ]);
        $job->handle(app(ThunderBotBrain::class));
    }

    public function test_keyword_trigger_sends_instant_reply_and_skips_ai(): void
    {
        Queue::fake();
        $conv = $this->conversation();

        KeywordTrigger::create([
            'workspace_id' => $this->workspace->id,
            'keyword' => 'delivery charge',
            'match_type' => 'contains',
            'response_text' => 'Delivery is ৳60 inside Dhaka.',
            'skip_ai' => true,
        ]);

        $this->inbound($conv, 'What is the DELIVERY CHARGE?');

        // Instant reply sent (case-insensitive contains match)…
        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/1116210354903332/messages')
            && ($request->data()['message']['text'] ?? '') === 'Delivery is ৳60 inside Dhaka.'
        );
        // …and the AI was never consulted.
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'openrouter.ai'));
    }

    public function test_non_matching_message_still_reaches_ai(): void
    {
        Queue::fake();
        $conv = $this->conversation();

        KeywordTrigger::create([
            'workspace_id' => $this->workspace->id,
            'keyword' => 'delivery charge',
            'match_type' => 'contains',
            'response_text' => 'Delivery is ৳60.',
        ]);

        $this->inbound($conv, 'Do you have red shirts?');

        Http::assertSent(fn ($request) => str_contains($request->url(), 'openrouter.ai'));
        Http::assertNotSent(fn ($request) =>
            ($request->data()['message']['text'] ?? '') === 'Delivery is ৳60.'
        );
    }

    public function test_keyword_enrolls_conversation_in_drip(): void
    {
        Queue::fake();
        $conv = $this->conversation();

        $sequence = DripSequence::create([
            'workspace_id' => $this->workspace->id, 'name' => 'Welcome',
        ]);
        $sequence->steps()->create(['step_order' => 0, 'delay_minutes' => 5, 'message' => 'Welcome!']);
        $sequence->steps()->create(['step_order' => 1, 'delay_minutes' => 60, 'message' => 'Still there?']);

        KeywordTrigger::create([
            'workspace_id' => $this->workspace->id,
            'keyword' => 'hi',
            'match_type' => 'exact',
            'drip_sequence_id' => $sequence->id,
            'skip_ai' => true,
        ]);

        $this->inbound($conv, 'hi');

        $enrollment = DripEnrollment::where('conversation_id', $conv->id)->first();
        $this->assertNotNull($enrollment);
        $this->assertEquals('active', $enrollment->status);
        Queue::assertPushed(SendDripStep::class);
    }

    public function test_drip_step_sends_and_chains_next(): void
    {
        Queue::fake();
        $conv = $this->conversation();

        $sequence = DripSequence::create([
            'workspace_id' => $this->workspace->id, 'name' => 'Follow-up',
        ]);
        $sequence->steps()->create(['step_order' => 0, 'delay_minutes' => 5, 'message' => 'Step one']);
        $sequence->steps()->create(['step_order' => 1, 'delay_minutes' => 60, 'message' => 'Step two']);

        $enrollment = DripEnrollment::create([
            'drip_sequence_id' => $sequence->id,
            'conversation_id' => $conv->id,
            'current_step' => 0,
            'status' => 'active',
        ]);

        (new SendDripStep($enrollment->id))->handle();

        Http::assertSent(fn ($request) =>
            ($request->data()['message']['text'] ?? '') === 'Step one'
        );
        $this->assertEquals(1, $enrollment->fresh()->current_step);
        $this->assertEquals('active', $enrollment->fresh()->status);
        Queue::assertPushed(SendDripStep::class);

        // Last step completes the enrollment.
        (new SendDripStep($enrollment->id))->handle();
        $this->assertEquals('completed', $enrollment->fresh()->status);
    }

    public function test_drip_step_outside_24h_window_completes_quietly(): void
    {
        Queue::fake();
        $conv = $this->conversation();
        $conv->update(['last_customer_message_at' => now()->subDays(2)]);

        $sequence = DripSequence::create([
            'workspace_id' => $this->workspace->id, 'name' => 'Stale',
        ]);
        $sequence->steps()->create(['step_order' => 0, 'delay_minutes' => 5, 'message' => 'Hello?']);

        $enrollment = DripEnrollment::create([
            'drip_sequence_id' => $sequence->id,
            'conversation_id' => $conv->id,
            'status' => 'active',
        ]);

        (new SendDripStep($enrollment->id))->handle();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/messages'));
        $this->assertEquals('completed', $enrollment->fresh()->status);
    }

    public function test_customer_reply_cancels_drip_when_enabled(): void
    {
        Queue::fake();
        $conv = $this->conversation();

        $sequence = DripSequence::create([
            'workspace_id' => $this->workspace->id,
            'name' => 'Nurture',
            'cancel_on_reply' => true,
        ]);
        DripEnrollment::create([
            'drip_sequence_id' => $sequence->id,
            'conversation_id' => $conv->id,
            'status' => 'active',
        ]);

        $this->inbound($conv, 'thanks, I already ordered');

        $this->assertEquals(
            'cancelled',
            DripEnrollment::where('conversation_id', $conv->id)->first()->status
        );
    }

    public function test_trigger_crud_api(): void
    {
        $created = $this->auth()->postJson('/api/client/automations/triggers', [
            'keyword' => 'offer',
            'match_type' => 'contains',
            'response_text' => 'Current offers: …',
        ])->assertCreated()->json('trigger');

        $this->auth()->getJson('/api/client/automations/triggers')
            ->assertOk()
            ->assertJsonFragment(['keyword' => 'offer']);

        $this->auth()->patchJson('/api/client/automations/triggers/'.$created['id'], [
            'is_active' => false,
        ])->assertOk();

        $this->auth()->deleteJson('/api/client/automations/triggers/'.$created['id'])
            ->assertOk();

        $this->assertDatabaseMissing('keyword_triggers', ['id' => $created['id']]);
    }

    public function test_sequence_crud_api(): void
    {
        $created = $this->auth()->postJson('/api/client/automations/sequences', [
            'name' => 'Abandoned browse',
            'steps' => [
                ['delay_minutes' => 30, 'message' => 'Still looking?'],
                ['delay_minutes' => 1440, 'message' => 'Last chance!'],
            ],
        ])->assertCreated()->json('sequence');

        $this->assertCount(2, $created['steps']);
        $this->assertEquals(0, $created['steps'][0]['step_order']);

        $this->auth()->getJson('/api/client/automations/sequences')
            ->assertOk()
            ->assertJsonFragment(['name' => 'Abandoned browse']);
    }

    public function test_keyword_with_canned_reply_but_skip_ai_false_still_consults_ai(): void
    {
        Queue::fake();
        $conv = $this->conversation();

        KeywordTrigger::create([
            'workspace_id' => $this->workspace->id,
            'keyword' => 'delivery charge',
            'match_type' => 'contains',
            'response_text' => 'Delivery is ৳60 inside Dhaka.',
            'skip_ai' => false,
        ]);

        $this->inbound($conv, 'What is the DELIVERY CHARGE?');

        // Canned reply is still sent...
        Http::assertSent(fn ($request) =>
            str_contains($request->url(), '/1116210354903332/messages')
            && ($request->data()['message']['text'] ?? '') === 'Delivery is ৳60 inside Dhaka.'
        );
        // ...but skip_ai=false means the AI also replies (contract: skip_ai decides).
        Http::assertSent(fn ($request) => str_contains($request->url(), 'openrouter.ai'));
    }
}