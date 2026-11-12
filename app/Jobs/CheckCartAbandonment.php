<?php

namespace App\Jobs;

use App\Models\CartSession;
use App\Models\Order;
use App\Services\ThunderBot\CartTracker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Delayed idempotent check: marks idle sessions abandoned and fires
 * recovery reminders (first at abandonment, second ~20h later).
 * Every cart touch schedules its own check, so overlapping copies are
 * expected and harmless — a check that finds the session still active
 * simply returns. Never re-dispatches itself (delay-ignoring queue
 * drivers would spin forever).
 */
class CheckCartAbandonment implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 60;

    public function __construct(public string $sessionId) {}

    public function handle(): void
    {
        $session = CartSession::with('conversation.page.workspace')->find($this->sessionId);
        if (! $session) {
            return;
        }

        $workspace = $session->conversation?->page?->workspace;

        // Second-reminder pass for still-abandoned sessions.
        if ($session->status === 'abandoned') {
            if ($session->reminders_sent < CartTracker::maxReminders($workspace)
                && $this->recoveryEnabled($session)) {
                SendCartReminder::dispatch($session->id);
            }

            return;
        }

        if ($session->status !== 'active' || empty($session->items)) {
            return;
        }

        $idleMinutes = CartTracker::abandonAfterMinutes($workspace);
        $idleSince = $session->last_activity_at ?? $session->created_at;
        $abandonAt = $idleSince->copy()->addMinutes($idleMinutes);

        if (now()->lt($abandonAt)) {
            // Touched again since this check was scheduled — a newer
            // check is already queued from that touch. Just return.
            return;
        }

        // An order may have landed without the tool hook (dashboard order).
        $ordered = Order::where('conversation_id', $session->conversation_id)
            ->where('created_at', '>', now()->subMinutes(CartTracker::abandonAfterMinutes($workspace) + 5))
            ->exists();
        if ($ordered) {
            $session->update(['status' => 'ordered']);

            return;
        }

        $session->update(['status' => 'abandoned', 'abandoned_at' => now()]);
        Log::info('thunderbot.cart.abandoned', ['cart_session_id' => $session->id]);

        if ($this->recoveryEnabled($session)) {
            SendCartReminder::dispatch($session->id);
        }

        // Second reminder after the workspace's configured delay (still
        // inside Meta's 24h window at the default 20h).
        self::dispatch($session->id)
            ->delay(now()->addHours(CartTracker::secondReminderDelayHours($workspace)));
    }

    protected function recoveryEnabled(CartSession $session): bool
    {
        $workspace = $session->conversation?->page?->workspace;

        return $workspace
            ? $workspace->setting('cart_recovery_enabled', true) == true
            : true;
    }
}
