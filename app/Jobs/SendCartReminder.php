<?php

namespace App\Jobs;

use App\Models\CartSession;
use App\Services\ThunderBot\CartTracker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Send one abandoned-cart reminder. Re-checks opt-out, human handoff and
 * Meta's 24h messaging window at send time — identical guardrails to
 * broadcasts.
 */
class SendCartReminder implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 60;

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function __construct(public string $sessionId) {}

    public function handle(): void
    {
        $session = CartSession::with('conversation.page.workspace')->find($this->sessionId);
        if (! $session || $session->status !== 'abandoned') {
            return;
        }

        $workspace = $session->conversation?->page?->workspace;

        if ($session->reminders_sent >= CartTracker::maxReminders($workspace)) {
            return;
        }

        $conversation = $session->conversation;
        if (! $this->stillReachable($conversation)) {
            Log::info('thunderbot.cart.reminder_skipped', [
                'cart_session_id' => $session->id,
                'reason' => 'not reachable',
            ]);

            return;
        }

        $message = $this->message($session);
        $result = $conversation->page->messengerClient()->setConversation($conversation)->sendText($conversation->psid, $message);

        if (isset($result['error']) || ($result['suppressed'] ?? false) === true) {
            Log::warning('thunderbot.cart.reminder_failed', [
                'cart_session_id' => $session->id,
                'error' => $result['error'] ?? 'suppressed',
            ]);

            return;
        }

        $session->increment('reminders_sent');
        Log::info('thunderbot.cart.reminder_sent', ['cart_session_id' => $session->id]);
    }

    protected function message(CartSession $session): string
    {
        $workspace = $session->conversation?->page?->workspace;
        $template = $workspace?->setting('cart_recovery_message');

        $names = $session->itemNames();

        if (is_string($template) && trim($template) !== '') {
            return str_replace('{items}', $names !== '' ? $names : 'your items', $template);
        }

        $what = $names !== '' ? $names : 'the items you were looking at';

        return "Hi! Just checking — you were looking at {$what}. Still interested? Reply here and I'll help you complete your order.";
    }

    protected function stillReachable($conversation): bool
    {
        if (! $conversation) {
            return false;
        }
        if ($conversation->opted_out || $conversation->status === 'human') {
            return false;
        }
        if ($conversation->human_active_until && $conversation->human_active_until->isFuture()) {
            return false;
        }
        // Meta 24h messaging window.
        if (! $conversation->last_customer_message_at
            || $conversation->last_customer_message_at->lt(now()->subDay())) {
            return false;
        }

        return true;
    }
}
