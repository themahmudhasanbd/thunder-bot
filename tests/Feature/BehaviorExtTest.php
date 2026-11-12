<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Conversation;
use App\Models\Page;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ThunderBot\AiProvider;
use App\Services\ThunderBot\AiResult;
use App\Services\ThunderBot\CartTracker;
use App\Services\ThunderBot\OffHoursGuard;
use App\Services\ThunderBot\ThunderBotBrain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Behavior changes: welcome/fallback message settings, off-hours &
 * holiday gating, cart tuning via settings, per-page broadcast daily cap.
 */
class BehaviorExtTest extends TestCase
{
    use RefreshDatabase;

    protected Workspace $workspace;
    protected Page $page;
    protected Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('messenger.ai_key', 'test-key');
        Config::set('messenger.ai_base_url', 'https://openrouter.ai/api/v1');

        $this->workspace = Workspace::create(['name' => 'Behavior Store', 'slug' => 'behavior-'.uniqid()]);
        $this->page = Page::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => 'page-behavior-1',
            'name' => 'Behavior Page',
            'encrypted_token' => Crypt::encryptString('fake-page-token'),
            'bot_enabled' => true,
        ]);
        $this->conversation = Conversation::create([
            'page_id' => $this->page->id,
            'psid' => 'user-behavior-1',
            'status' => 'bot',
        ]);
    }

    /** NOTE: Http::fake() is registered exactly once per test (see helpers). */
    protected function fakeGraph(array $overrides = []): void
    {
        Http::fake(array_merge([
            'graph.facebook.com*' => Http::response(['message_id' => 'mid.1'], 200),
        ], $overrides));
    }

    protected function brainWith(AiProvider $provider): ThunderBotBrain
    {
        return new ThunderBotBrain($provider);
    }

    protected function throwingProvider(): AiProvider
    {
        return new class implements AiProvider
        {
            public bool $called = false;

            public function chat(array $messages, array $tools, array $options = []): AiResult
            {
                $this->called = true;

                throw new \RuntimeException('AI must not be called');
            }
        };
    }

    protected function emptyProvider(): AiProvider
    {
        return new class implements AiProvider
        {
            public array $lastOptions = [];

            public function chat(array $messages, array $tools, array $options = []): AiResult
            {
                $this->lastOptions = $options;

                return new AiResult(content: null, toolCalls: [], rawMessage: []);
            }
        };
    }

    // -------------------------------------------------- welcome / fallback

    public function test_get_started_uses_custom_welcome_message(): void
    {
        $this->fakeGraph();
        $this->workspace->updateSettings(['welcome_message' => 'Salam! Custom welcome here.']);

        $brain = $this->brainWith($this->emptyProvider());
        $brain->handlePostback($this->conversation->fresh(), 'get_started', 'Get Started');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/messages')
                && str_contains((string) ($request['message']['text'] ?? ''), 'Salam! Custom welcome here.');
        });
    }

    public function test_get_started_falls_back_to_default_greeting(): void
    {
        $this->fakeGraph();

        $brain = $this->brainWith($this->emptyProvider());
        $brain->handlePostback($this->conversation->fresh(), 'get_started', 'Get Started');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/messages')
                && str_contains((string) ($request['message']['text'] ?? ''), 'Welcome to');
        });
    }

    public function test_brain_uses_custom_fallback_message(): void
    {
        $this->workspace->updateSettings(['fallback_message' => 'Custom fallback: a human will help soon.']);

        $brain = $this->brainWith($this->emptyProvider());
        $result = $brain->simulate($this->conversation->fresh(), 'hello');

        $this->assertSame('Custom fallback: a human will help soon.', $result['reply']);
    }

    public function test_brain_passes_workspace_ai_options_to_provider(): void
    {
        $this->workspace->updateSettings(['ai_temperature' => 0.9, 'ai_max_tokens' => 1500]);

        $provider = $this->emptyProvider();
        $brain = $this->brainWith($provider);
        $brain->simulate($this->conversation->fresh(), 'hello');

        $this->assertSame(0.9, $provider->lastOptions['temperature']);
        $this->assertSame(1500, $provider->lastOptions['max_tokens']);
    }

    // -------------------------------------------------- off-hours guard

    public function test_off_hours_guard_state_holiday(): void
    {
        $this->workspace->updateSettings([
            'holiday_mode' => true,
            'holiday_message' => 'Custom holiday msg',
        ]);
        $ws = $this->workspace->fresh();

        $this->assertSame('holiday', OffHoursGuard::state($ws));
        $this->assertSame('Custom holiday msg', OffHoursGuard::holidayMessage($ws));
        $this->assertSame(
            OffHoursGuard::DEFAULT_HOLIDAY_MESSAGE,
            OffHoursGuard::holidayMessage(tap($ws, fn ($w) => $w->updateSettings(['holiday_message' => null])))
        );
    }

    public function test_off_hours_guard_ignores_free_text_business_hours(): void
    {
        // Free text is not a schedule — fail open (always "open").
        $this->workspace->updateSettings([
            'off_hours_mode' => 'pause',
            'business_hours' => '9am - 6pm, Sat closed',
        ]);

        $this->assertNull(OffHoursGuard::state($this->workspace->fresh()));
    }

    public function test_off_hours_guard_pause_when_closed(): void
    {
        $this->workspace->updateSettings([
            'off_hours_mode' => 'pause',
            // Empty intervals every day = always closed.
            'business_hours' => '{"mon":[],"tue":[],"wed":[],"thu":[],"fri":[],"sat":[],"sun":[]}',
        ]);

        $this->assertSame('pause', OffHoursGuard::state($this->workspace->fresh()));
    }

    public function test_off_hours_guard_open_during_hours(): void
    {
        $this->workspace->updateSettings([
            'off_hours_mode' => 'away_message',
            // Open all day, every day.
            'business_hours' => '{"mon":[["00:00","23:59"]],"tue":[["00:00","23:59"]],"wed":[["00:00","23:59"]],"thu":[["00:00","23:59"]],"fri":[["00:00","23:59"]],"sat":[["00:00","23:59"]],"sun":[["00:00","23:59"]]}',
        ]);

        $this->assertNull(OffHoursGuard::state($this->workspace->fresh()));
    }

    public function test_brain_pause_mode_skips_ai_and_sends_nothing(): void
    {
        $this->fakeGraph();
        $this->workspace->updateSettings([
            'off_hours_mode' => 'pause',
            'business_hours' => '{"mon":[],"tue":[],"wed":[],"thu":[],"fri":[],"sat":[],"sun":[]}',
        ]);

        $provider = $this->throwingProvider();
        $brain = $this->brainWith($provider);
        $brain->reply($this->conversation->fresh(), 'hello');

        $this->assertFalse($provider->called);
        Http::assertNothingSent();
    }

    public function test_brain_away_mode_sends_away_message_without_ai(): void
    {
        $this->fakeGraph();
        $this->workspace->updateSettings([
            'off_hours_mode' => 'away_message',
            'away_message' => 'We are away — back at 9am!',
            'business_hours' => '{"mon":[],"tue":[],"wed":[],"thu":[],"fri":[],"sat":[],"sun":[]}',
        ]);

        $provider = $this->throwingProvider();
        $brain = $this->brainWith($provider);
        $brain->reply($this->conversation->fresh(), 'hello');

        $this->assertFalse($provider->called);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/messages')
                && str_contains((string) ($request['message']['text'] ?? ''), 'We are away — back at 9am!');
        });
    }

    public function test_brain_holiday_mode_sends_holiday_message(): void
    {
        $this->fakeGraph();
        $this->workspace->updateSettings(['holiday_mode' => true]);

        $provider = $this->throwingProvider();
        $brain = $this->brainWith($provider);
        $brain->reply($this->conversation->fresh(), 'hello');

        $this->assertFalse($provider->called);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/messages')
                && str_contains((string) ($request['message']['text'] ?? ''), 'on holiday');
        });
    }

    // -------------------------------------------------- cart tuning

    public function test_cart_tracker_reads_workspace_settings(): void
    {
        $this->assertSame(60, CartTracker::abandonAfterMinutes(null));
        $this->assertSame(2, CartTracker::maxReminders(null));
        $this->assertSame(20, CartTracker::secondReminderDelayHours(null));

        $this->workspace->updateSettings([
            'cart_idle_minutes' => 30,
            'cart_max_reminders' => 0,
            'cart_reminder_delay_hours' => 5,
        ]);
        $ws = $this->workspace->fresh();

        $this->assertSame(30, CartTracker::abandonAfterMinutes($ws));
        $this->assertSame(0, CartTracker::maxReminders($ws));
        $this->assertSame(5, CartTracker::secondReminderDelayHours($ws));
    }

    // -------------------------------------------------- broadcast cap

    private function clientAuth()
    {
        $user = User::create([
            'name' => 'Client', 'email' => 'client@example.com', 'password' => 'secret123',
            'role' => 'client', 'workspace_id' => $this->workspace->id,
        ]);

        return $this->withHeader('Authorization', 'Bearer '.$user->createToken('dashboard')->plainTextToken);
    }

    public function test_broadcast_store_blocks_when_daily_cap_reached(): void
    {
        Queue::fake();

        $broadcast = Broadcast::create([
            'workspace_id' => $this->workspace->id,
            'page_id' => $this->page->id,
            'name' => 'Earlier',
            'message' => 'hi',
            'segment' => 'all',
            'status' => 'sent',
        ]);

        // 10 sent today on this page; cap floor is 10.
        for ($i = 0; $i < 10; $i++) {
            $conv = Conversation::create([
                'page_id' => $this->page->id,
                'psid' => 'cap-user-'.$i,
                'status' => 'bot',
            ]);
            BroadcastRecipient::create([
                'broadcast_id' => $broadcast->id,
                'conversation_id' => $conv->id,
                'psid' => 'psid-'.$i,
                'status' => 'sent',
                'sent_at' => now()->subHour(),
            ]);
        }

        $this->workspace->updateSettings(['broadcast_daily_cap' => 10]);

        $this->clientAuth()->postJson('/api/client/broadcasts', [
            'name' => 'New blast',
            'page_id' => $this->page->id,
            'segment' => 'all',
            'message' => 'Hello everyone',
        ])->assertStatus(422)
            ->assertJson(['code' => 'broadcast_cap_reached']);
    }

    public function test_broadcast_store_allows_below_cap(): void
    {
        Queue::fake();
        $this->workspace->updateSettings(['broadcast_daily_cap' => 10]);

        $this->clientAuth()->postJson('/api/client/broadcasts', [
            'name' => 'New blast',
            'page_id' => $this->page->id,
            'segment' => 'all',
            'message' => 'Hello everyone',
        ])->assertCreated();
    }
}
