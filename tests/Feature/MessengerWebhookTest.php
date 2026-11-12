<?php

namespace Tests\Feature;

use App\Jobs\ProcessMessengerEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MessengerWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('messenger.verify_token', 'test-verify-token');
        Config::set('messenger.app_secret', 'test-app-secret');
    }

    public function test_valid_handshake_returns_challenge(): void
    {
        $response = $this->get('/webhooks/messenger?hub.mode=subscribe&hub.verify_token=test-verify-token&hub.challenge=CHALLENGE123');
        $response->assertStatus(200);
        $response->assertSee('CHALLENGE123', false);
    }

    public function test_wrong_verify_token_returns_403(): void
    {
        $response = $this->get('/webhooks/messenger?hub.mode=subscribe&hub.verify_token=wrong-token&hub.challenge=CHALLENGE123');
        $response->assertStatus(403);
    }

    public function test_post_with_valid_signature_returns_event_received(): void
    {
        $body = json_encode(['object' => 'page', 'entry' => [['id' => '123']]]);
        $sig = 'sha256=' . hash_hmac('sha256', $body, 'test-app-secret');
        $response = $this->call('POST', '/webhooks/messenger', [], [], [],
            ['HTTP_X-Hub-Signature-256' => $sig, 'CONTENT_TYPE' => 'application/json'], $body);
        $response->assertStatus(200);
        $response->assertSee('EVENT_RECEIVED', false);
    }

    public function test_post_with_bad_signature_returns_403(): void
    {
        $body = json_encode(['object' => 'page']);
        $response = $this->call('POST', '/webhooks/messenger', [], [], [],
            ['HTTP_X-Hub-Signature-256' => 'sha256=deadbeef', 'CONTENT_TYPE' => 'application/json'], $body);
        $response->assertStatus(403);
    }

    public function test_post_with_valid_signature_dispatches_process_messenger_event(): void
    {
        Queue::fake();

        $body = json_encode(['object' => 'page', 'entry' => [['id' => '123', 'messaging' => []]]]);
        $sig = 'sha256=' . hash_hmac('sha256', $body, 'test-app-secret');
        $response = $this->call('POST', '/webhooks/messenger', [], [], [],
            ['HTTP_X-Hub-Signature-256' => $sig, 'CONTENT_TYPE' => 'application/json'], $body);

        $response->assertStatus(200);
        Queue::assertPushed(ProcessMessengerEvent::class, function (ProcessMessengerEvent $job) {
            return ($job->payload['entry'][0]['id'] ?? null) === '123';
        });
    }
}
