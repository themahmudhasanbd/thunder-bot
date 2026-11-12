<?php

namespace App\Jobs;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Fan out a broadcast: resolve the segment to conversations (24h-window
 * compliant), create recipient rows, and stagger one send job per
 * recipient so Meta rate limits are respected.
 */
class ProcessBroadcast implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 300;

    public function __construct(public string $broadcastId) {}

    public function handle(): void
    {
        $broadcast = Broadcast::find($this->broadcastId);
        if (! $broadcast) {
            return;
        }
        if ($broadcast->status === 'cancelled') {
            Log::info('thunderbot.broadcast.cancelled_skip', ['broadcast_id' => $broadcast->id]);

            return;
        }
        if (! in_array($broadcast->status, ['scheduled', 'sending'], true)) {
            return;
        }

        $broadcast->update(['status' => 'sending']);

        $stagger = 0;
        foreach ($broadcast->recipientConversations()->cursor() as $conversation) {
            $recipient = BroadcastRecipient::firstOrCreate(
                ['broadcast_id' => $broadcast->id, 'conversation_id' => $conversation->id],
                ['psid' => $conversation->psid, 'status' => 'pending']
            );
            if ($recipient->status === 'pending' && $recipient->wasRecentlyCreated) {
                SendBroadcastMessage::dispatch($recipient->id)
                    ->delay(now()->addSeconds($stagger * 2));
                $stagger++;
            }
        }

        $total = $broadcast->recipients()->count();
        $broadcast->update(['total_recipients' => $total]);

        if ($total === 0) {
            $broadcast->update(['status' => 'sent']);
        }

        Log::info('thunderbot.broadcast.fanned_out', [
            'broadcast_id' => $broadcast->id,
            'recipients' => $total,
        ]);
    }
}
