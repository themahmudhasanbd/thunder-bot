<?php

namespace App\Jobs;

use App\Models\DripEnrollment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

/**
 * Send one drip step, then chain the next step with its configured delay.
 *
 * Every step re-checks reachability at send time: opted-out, handed off to a
 * human, or outside Meta's 24-hour messaging window ⇒ enrollment ends
 * (completed when the window lapsed, cancelled never happens here — a fresh
 * customer reply cancels via ProcessMessengerEvent when cancel_on_reply).
 */
class SendDripStep implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function __construct(public string $enrollmentId) {}

    public function handle(): void
    {
        $enrollment = DripEnrollment::find($this->enrollmentId);
        if (!$enrollment || $enrollment->status !== 'active') {
            return;
        }

        $sequence = $enrollment->sequence;
        if (!$sequence || !$sequence->is_active) {
            $enrollment->update(['status' => 'cancelled']);
            return;
        }

        $conversation = $enrollment->conversation;
        if (!$conversation) {
            $enrollment->update(['status' => 'cancelled']);
            return;
        }

        // Reachability gate at send time.
        if ($conversation->opted_out || $conversation->status === 'human') {
            $enrollment->update(['status' => 'cancelled']);
            return;
        }
        $lastCustomer = $conversation->last_customer_message_at;
        if (!$lastCustomer || $lastCustomer->lt(now()->subHours(24))) {
            // Outside the 24h window — stop quietly rather than violate policy.
            $enrollment->update(['status' => 'completed']);
            return;
        }

        $step = $sequence->steps()
            ->where('step_order', $enrollment->current_step)
            ->first();

        if (!$step) {
            $enrollment->update(['status' => 'completed']);
            return;
        }

        try {
            $client = $conversation->page->messengerClient()->setConversation($conversation);
            $client->sendText($conversation->psid, $step->message);
            $conversation->messages()->create([
                'direction' => 'out',
                'sender' => 'bot',
                'body' => $step->message,
                'payload' => [
                    'via' => 'send_api',
                    'kind' => 'drip_step',
                    'drip_sequence_id' => $sequence->id,
                    'step_order' => $step->step_order,
                ],
            ]);
            $conversation->update(['last_message_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.drip.send_failed', [
                'enrollment_id' => $enrollment->id,
                'step' => $step->step_order,
                'error' => $e->getMessage(),
            ]);
            // Retry via backoff; give up the enrollment only after tries exhaust.
            throw $e;
        }

        $enrollment->increment('current_step');

        $next = $sequence->steps()
            ->where('step_order', $enrollment->current_step)
            ->first();

        if ($next) {
            self::dispatch($enrollment->id)->delay(now()->addMinutes($next->delay_minutes));
        } else {
            $enrollment->update(['status' => 'completed']);
        }
    }
}
