<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Workspace settings extension: new AI/behavior/off-hours/cart/broadcast
 * keys round-trip through PUT /api/client/settings with sane defaults,
 * and validation rejects out-of-range values.
 */
class WorkspaceSettingsExtTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private function auth()
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);

        return $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = Workspace::create(['name' => 'Settings Store', 'slug' => 'settings-'.uniqid()]);
    }

    public function test_new_keys_round_trip_with_defaults(): void
    {
        $payload = [
            'welcome_message' => 'Hello! Welcome to our shop.',
            'fallback_message' => 'Sorry, let me get a human for you.',
            'handoff_notify_email' => false,
            'handoff_notify_telegram' => false,
            'ai_temperature' => 0.7,
            'ai_max_tokens' => 1200,
            'vision_temperature' => 0.5,
            'vision_max_tokens' => 600,
            'timezone' => 'Asia/Dhaka',
            'business_hours' => '{"mon":[["09:00","18:00"]]}',
            'off_hours_mode' => 'away_message',
            'away_message' => 'We are away right now.',
            'holiday_mode' => true,
            'holiday_message' => 'Eid Mubarak! Back soon.',
            'notify_new_order' => false,
            'notify_payment_request' => false,
            'notify_subscription_warnings' => false,
            'digest_enabled' => true,
            'digest_frequency' => 'weekly',
            'cart_idle_minutes' => 30,
            'cart_max_reminders' => 1,
            'cart_reminder_delay_hours' => 10,
            'broadcast_daily_cap' => 500,
        ];

        $response = $this->auth()->putJson('/api/client/settings', $payload)->assertOk();
        $settings = $response->json('settings');

        foreach ($payload as $key => $value) {
            $this->assertEquals($value, $settings[$key], "settings.{$key} mismatch");
        }

        // Persisted on the workspace.
        $stored = $this->workspace->fresh()->settings;
        $this->assertSame('Hello! Welcome to our shop.', $stored['welcome_message']);
        $this->assertSame(500, $stored['broadcast_daily_cap']);
    }

    public function test_defaults_are_sane_when_nothing_set(): void
    {
        $settings = $this->auth()->getJson('/api/client/settings')->assertOk()->json('settings');

        $this->assertNull($settings['welcome_message']);
        $this->assertNull($settings['fallback_message']);
        $this->assertTrue($settings['handoff_notify_email']);
        $this->assertTrue($settings['handoff_notify_telegram']);
        $this->assertSame(0.4, (float) $settings['ai_temperature']);
        $this->assertSame(800, (int) $settings['ai_max_tokens']);
        $this->assertSame(0.2, (float) $settings['vision_temperature']);
        $this->assertSame(400, (int) $settings['vision_max_tokens']);
        $this->assertSame('Asia/Dhaka', $settings['timezone']);
        $this->assertSame('disabled', $settings['off_hours_mode']);
        $this->assertFalse($settings['holiday_mode']);
        $this->assertTrue($settings['notify_new_order']);
        $this->assertTrue($settings['notify_payment_request']);
        $this->assertTrue($settings['notify_subscription_warnings']);
        $this->assertFalse($settings['digest_enabled']);
        $this->assertSame('daily', $settings['digest_frequency']);
        $this->assertSame(60, (int) $settings['cart_idle_minutes']);
        $this->assertSame(2, (int) $settings['cart_max_reminders']);
        $this->assertSame(20, (int) $settings['cart_reminder_delay_hours']);
        $this->assertSame(1000, (int) $settings['broadcast_daily_cap']);
    }

    public function test_validation_rejects_out_of_range_values(): void
    {
        $auth = $this->auth();

        $auth->putJson('/api/client/settings', ['ai_temperature' => 2.5])
            ->assertStatus(422)->assertJsonValidationErrors(['ai_temperature']);
        $auth->putJson('/api/client/settings', ['ai_max_tokens' => 50])
            ->assertStatus(422)->assertJsonValidationErrors(['ai_max_tokens']);
        $auth->putJson('/api/client/settings', ['vision_max_tokens' => 5000])
            ->assertStatus(422)->assertJsonValidationErrors(['vision_max_tokens']);
        $auth->putJson('/api/client/settings', ['off_hours_mode' => 'sometimes'])
            ->assertStatus(422)->assertJsonValidationErrors(['off_hours_mode']);
        $auth->putJson('/api/client/settings', ['digest_frequency' => 'monthly'])
            ->assertStatus(422)->assertJsonValidationErrors(['digest_frequency']);
        $auth->putJson('/api/client/settings', ['cart_idle_minutes' => 3])
            ->assertStatus(422)->assertJsonValidationErrors(['cart_idle_minutes']);
        $auth->putJson('/api/client/settings', ['cart_max_reminders' => 9])
            ->assertStatus(422)->assertJsonValidationErrors(['cart_max_reminders']);
        $auth->putJson('/api/client/settings', ['broadcast_daily_cap' => 5])
            ->assertStatus(422)->assertJsonValidationErrors(['broadcast_daily_cap']);
        $auth->putJson('/api/client/settings', ['welcome_message' => str_repeat('x', 501)])
            ->assertStatus(422)->assertJsonValidationErrors(['welcome_message']);
    }
}
