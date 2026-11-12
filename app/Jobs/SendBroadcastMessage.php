<?php

namespace App\Jobs;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Conversation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Send one broadcast message. Re-checks 24h-window compliance and opt-out
 * at send time, then marks the broadcast sent once no recipient is pending.
 */
class SendBroadcastMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 60;

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function __construct(public string $recipientId) {}

    public function handle(): void
    {
        $recipient = BroadcastRecipient::with('broadcast.page')->find($this->recipientId);
        if (! $recipient || $recipient->status !== 'pending') {
            return;
        }

        $broadcast = $recipient->broadcast;
        if (! $broadcast || $broadcast->status === 'cancelled') {
            $recipient->update(['status' => 'skipped', 'error' => 'broadcast cancelled']);
            $this->maybeMarkSent($broadcast);

            return;
        }

        $conversation = Conversation::find($recipient->conversation_id);
        if (! $this->stillReachable($conversation)) {
            $recipient->update(['status' => 'skipped', 'error' => 'no longer reachable']);
            $broadcast->increment('failed_count');
            $this->maybeMarkSent($broadcast);

            return;
        }

        $result = $broadcast->page->messengerClient()->setConversation($conversation)->sendText($recipient->psid, $broadcast->message);

        if (isset($result['error']) || ($result['suppressed'] ?? false) === true) {
            $recipient->update([
                'status' => 'failed',
                'error' => substr((string) ($result['error'] ?? 'suppressed'), 0, 500),
            ]);
            $broadcast->increment('failed_count');
            Log::warning('thunderbot.broadcast.send_failed', [
                'broadcast_id' => $broadcast->id,
                'recipient_id' => $recipient->id,
                'error' => $result['error'] ?? 'suppressed',
            ]);
        } else {
            $recipient->update(['status' => 'sent', 'sent_at' => now()]);
            $broadcast->increment('sent_count');
        }

        $this->maybeMarkSent($broadcast);
    }

    protected function stillReachable(?Conversation $conversation): bool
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

    protected function maybeMarkSent(?Broadcast $broadcast): void
    {
        if (! $broadcast || $broadcast->status !== 'sending') {
            return;
        }
        $pending = $broadcast->recipients()->where('status', 'pending')->count();
        if ($pending === 0) {
            $broadcast->update(['status' => 'sent']);
            Log::info('thunderbot.broadcast.sent', ['broadcast_id' => $broadcast->id]);
        }
    }
}
