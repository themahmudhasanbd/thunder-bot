<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_health_endpoint_reports_db_and_queue(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonStructure(['status', 'version', 'db', 'queue_pending', 'queue_failed'])
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('db', 'ok');
    }

    public function test_login_is_rate_limited(): void
    {
        // 5 attempts allowed per minute; the 6th must be throttled.
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong']);
        }

        $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'wrong'])
            ->assertStatus(429);
    }

    public function test_webhook_verify_is_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get('/webhooks/messenger');
        }

        $this->get('/webhooks/messenger')->assertStatus(429);
    }

    public function test_health_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/health');
        }

        $this->getJson('/api/health')->assertStatus(429);
    }
}
