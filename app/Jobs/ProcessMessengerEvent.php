<?php

namespace App\Jobs;

use App\Jobs\MatchProductImage;
use App\Jobs\SendDripStep;
use App\Models\Conversation;
use App\Models\ProductImageMatch;
use App\Models\DripEnrollment;
use App\Models\KeywordTrigger;
use App\Models\Message;
use App\Models\Page;
use App\Services\ThunderBot\ThunderBotBrain;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Process one inbound Messenger webhook payload off the request path.
 * Idempotent: inbound messages are deduplicated by their Meta `mid`
 * (plus payload-level event keys in the webhook controller).
 *
 * Also owns the 24h-window clock (last_customer_message_at) and the
 * opt-out/opt-in keyword gate — an opted-out conversation stays silent
 * except for the single confirmation message.
 */
class ProcessMessengerEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 150;

    /** Exact-match keywords (trimmed, case-insensitive). */
    public const OPT_OUT_KEYWORDS = [
        'stop', 'unsubscribe', 'cancel',
        'বন্ধ করুন', 'বন্ধ করো', 'বন্ধ',
    ];

    public const OPT_IN_KEYWORDS = [
        'start',
        'শুরু করুন', 'শুরু',
    ];

    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function __construct(public array $payload) {}

    /**
     * Inbound channel for this payload: 'messenger' (default) or
     * 'instagram'. Injected by the webhook controller from object=.
     */
    protected function channel(): string
    {
        return $this->payload['_channel'] ?? 'messenger';
    }

    public function handle(ThunderBotBrain $brain): void
    {
        foreach ($this->payload['entry'] ?? [] as $entry) {
            $pageId = (string) ($entry['id'] ?? '');
            if ($pageId === '') {
                continue;
            }

            $page = $this->channel() === 'instagram'
                ? Page::where('instagram_id', $pageId)->first()
                : Page::where('page_id', $pageId)->first();
            if (!$page) {
                Log::info('thunderbot.job.unknown_page', ['page_id' => $pageId, 'channel' => $this->channel()]);
                continue;
            }
            if (!$page->bot_enabled) {
                continue;
            }

            foreach ($entry['messaging'] ?? [] as $item) {
                try {
                    $this->handleMessagingItem($page, $item, $brain);
                } catch (\Throwable $e) {
                    Log::error('thunderbot.job.item_failed', [
                        'page_id' => $pageId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            foreach ($entry['standby'] ?? [] as $item) {
                try {
                    $this->handleStandbyItem($page, $item);
                } catch (\Throwable $e) {
                    Log::error('thunderbot.job.standby_failed', [
                        'page_id' => $pageId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    protected function handleMessagingItem(Page $page, array $item, ThunderBotBrain $brain): void
    {
        // Echoes are sent FROM the page — handle before the sender check.
        if (!empty($item['message']['is_echo'])) {
            $this->handleEchoItem($page, $item);

            return;
        }

        $senderId = (string) ($item['sender']['id'] ?? '');
        if ($senderId === '' || $senderId === $page->page_id) {
            return; // no sender, or our own echo without is_echo flag
        }

        $conversation = Conversation::firstOrCreate(
            ['page_id' => $page->id, 'psid' => $senderId, 'channel' => $this->channel()],
            ['status' => 'bot']
        );

        // Ad / link attribution (m.me ?ref=..., ad clicks). A pure
        // messaging_referrals event carries no message — store the ref
        // so the AI knows what "this" refers to, then stop.
        if (isset($item['referral']) && is_array($item['referral'])) {
            $this->storeReferral($conversation, $item['referral']);
            if (! isset($item['message']) && ! isset($item['postback'])) {
                $conversation->touch();

                return;
            }
        }

        // Delivery / read receipts: just refresh recency.
        if (isset($item['delivery']) || isset($item['read'])) {
            $conversation->touch();
            return;
        }

        // Handover protocol events (this app is the primary receiver):
        // take_thread_control arrives when another app (Page inbox) took
        // the thread from us; pass_thread_control arrives when control
        // comes back to us (agent marked Done in the inbox).
        if (isset($item['take_thread_control'])) {
            $conversation->update(['status' => 'human']);
            Log::info('thunderbot.thread.taken', ['conversation_id' => $conversation->id]);
            return;
        }

        if (isset($item['pass_thread_control'])) {
            $conversation->update(['status' => 'bot']);
            Log::info('thunderbot.thread.passed_back', ['conversation_id' => $conversation->id]);
            return;
        }

        if (isset($item['request_thread_control'])) {
            Log::info('thunderbot.thread.requested', ['conversation_id' => $conversation->id]);
            return;
        }

        if (isset($item['postback'])) {
            $postback = $item['postback'];
            $payloadStr = (string) ($postback['payload'] ?? '');
            $title = $postback['title'] ?? null;

            $conversation->messages()->create([
                'direction' => 'in',
                'body' => $title,
                'payload' => ['postback' => $payloadStr, 'raw' => $item],
            ]);

            if (isset($postback['referral']) && is_array($postback['referral'])) {
                $this->storeReferral($conversation, $postback['referral']);
            }
            $conversation->update([
                'last_message_at' => now(),
                'last_customer_message_at' => $this->customerMessageTime($conversation, $item),
            ]);

            if ($conversation->opted_out) {
                return; // opted out — stay silent
            }

            if ($conversation->status === 'human') {
                return; // handed off — stay silent
            }

            $brain->handlePostback($conversation, $payloadStr, $title);
            return;
        }

        if (isset($item['message'])) {
            $message = $item['message'];


            // Idempotency: Meta may redeliver the same mid.
            $mid = $message['mid'] ?? null;
            if ($mid && $conversation->messages()->where('payload->mid', $mid)->exists()) {
                return;
            }

            $text = $message['text'] ?? null;

            $conversation->messages()->create([
                'direction' => 'in',
                'body' => $text,
                'payload' => ['mid' => $mid, 'raw' => $item],
            ]);
            $conversation->update([
                'last_message_at' => now(),
                'last_customer_message_at' => $this->customerMessageTime($conversation, $item),
            ]);

            // Opt-out / opt-in keywords are honored even during handoff.
            if ($this->handleOptOutKeywords($conversation, $text)) {
                return;
            }

            if ($conversation->opted_out) {
                return; // opted out — stay silent
            }

            if ($conversation->status === 'human') {
                return; // handed off — stay silent
            }

            // Image attachments: download + vision-match via MatchProductImage.
            // The matcher job owns the reply, so skip the text AI flow.
            $imageUrl = $this->firstImageAttachmentUrl($message);
            if ($imageUrl) {
                $this->handleImageMessage($page, $conversation, $message, $imageUrl, $mid);

                return;
            }

            // A bare TrxID (customer paid the advance) attaches to the
            // open payment request and notifies the store — no AI reply.
            if ($this->handleTrxId($conversation, $text)) {
                return;
            }

            // A fresh customer reply cancels pending drips (when the
            // sequence wants that) before any new trigger fires.
            $this->cancelDripsOnReply($conversation);

            // Keyword triggers (instant reply and/or drip enrollment).
            if ($this->handleKeywordTrigger($conversation, $text)) {
                return;
            }

            $brain->reply($conversation, $text, $message);
        }
    }

    /**
     * Handle STOP/START style keywords. Returns true when the message was
     * fully handled here (no brain reply needed).
     */
    /**
     * If the message is a bare bKash/Nagad/Rocket TrxID (8-16 alphanumerics)
     * and this conversation has exactly one open payment request, attach the
     * TrxID, mark it verifying, and confirm — without waking the AI.
     */
    protected function handleTrxId(Conversation $conversation, ?string $text): bool
    {
        $text = trim((string) $text);
        if (!preg_match('/^[A-Za-z0-9]{6,16}$/', $text)) {
            return false;
        }

        $open = \App\Models\PaymentRequest::where('conversation_id', $conversation->id)
            ->whereIn('status', ['pending', 'verifying'])
            ->get();

        if ($open->count() !== 1) {
            return false;
        }

        $paymentRequest = \App\Services\ThunderBot\PaymentService::markVerifying($open->first(), strtoupper($text));
        \Illuminate\Support\Facades\Log::info('thunderbot.payment.trxid', [
            'payment_request_id' => $paymentRequest->id,
            'conversation_id' => $conversation->id,
        ]);

        $this->sendConfirmation(
            $conversation,
            "TrxID {$paymentRequest->trx_id} received — ৳".number_format((float) $paymentRequest->amount, 0).". We'll verify your payment shortly."
        );

        return true;
    }

    protected function handleOptOutKeywords(Conversation $conversation, ?string $text): bool
    {
        $normalized = mb_strtolower(trim((string) $text));
        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, self::OPT_IN_KEYWORDS, true)) {
            $wasOut = $conversation->opted_out;
            $conversation->update(['opted_out' => false]);
            $this->sendConfirmation(
                $conversation,
                "You're subscribed again — I'll reply to your messages here. Send STOP anytime to opt out."
            );
            Log::info('thunderbot.opt_in', ['conversation_id' => $conversation->id, 'was_out' => $wasOut]);

            return true;
        }

        if (in_array($normalized, self::OPT_OUT_KEYWORDS, true)) {
            $conversation->update(['opted_out' => true]);
            $this->sendConfirmation(
                $conversation,
                "You've been unsubscribed and won't receive further messages. Reply START anytime to opt back in."
            );
            Log::info('thunderbot.opt_out', ['conversation_id' => $conversation->id]);

            return true;
        }

        return false;
    }

    /**
     * The customer's own message time from Meta (milliseconds), used as
     * the 24h-window clock. Falls back to now() when Meta omits it.
     *
     * Two guards keep the clock honest:
     * - Future timestamps (Meta clock skew) are capped at now().
     * - The clock never moves backwards: a delayed or replayed webhook
     *   carrying an old timestamp must not silence the fresh reply the
     *   bot is about to send.
     */
    /**
     * Echo webhook: a message sent FROM the page. If the mid matches one of
     * our bot's sent messages it's our own echo (skip). Otherwise a human
     * admin wrote it in the Page inbox — record it and pause the AI so it
     * doesn't talk over the human.
     */
        /**
     * Persist Messenger referral attribution (ad / m.me ref params).
     * First ref wins — the conversation keeps its original arrival source.
     */
    protected function storeReferral(Conversation $conversation, array $referral): void
    {
        $ref = trim((string) ($referral['ref'] ?? ''));
        $source = trim((string) ($referral['source'] ?? ''));
        if ($ref === '' && $source === '') {
            return;
        }
        if ($conversation->referral_ref || $conversation->referral_source) {
            return; // keep the original arrival source
        }
        $conversation->update([
            'referral_ref' => $ref !== '' ? substr($ref, 0, 255) : null,
            'referral_source' => $source !== '' ? substr($source, 0, 64) : null,
        ]);
        Log::info('thunderbot.referral.stored', [
            'conversation_id' => $conversation->id,
            'ref' => $ref !== '' ? $ref : null,
            'source' => $source !== '' ? $source : null,
        ]);
    }

/**
     * Resolve the conversation for an echo (recipient = the customer)
     * and delegate to handleEcho().
     */
    protected function handleEchoItem(Page $page, array $item): void
    {
        $psid = (string) ($item['recipient']['id'] ?? '');
        if ($psid === '' || $psid === $page->page_id) {
            return;
        }

        $mid = $item['message']['mid'] ?? null;

        // Our own bot message echoed back? Skip without creating anything.
        if ($mid && Message::whereHas('conversation', fn ($q) => $q
                ->where('page_id', $page->id)
                ->where('psid', $psid)
                ->where('channel', $this->channel()))
                ->where('direction', 'out')
                ->where('payload->mid', $mid)
                ->exists()) {
            return;
        }

        // Only an existing chat can be taken over by a human — never
        // create conversations from echoes.
        $conversation = Conversation::where('page_id', $page->id)
            ->where('psid', $psid)
            ->where('channel', $this->channel())
            ->first();
        if (!$conversation) {
            return;
        }

        $this->handleEcho($conversation, $page, $item['message'] ?? []);
    }

    protected function handleEcho(Conversation $conversation, $page, array $message): void
    {
        $mid = $message['mid'] ?? null;
        $text = $message['text'] ?? null;

        // Human admin message.
        $conversation->messages()->create([
            'direction' => 'out',
            'sender' => 'human',
            'body' => $text,
            'payload' => ['human_admin' => true, 'mid' => $mid],
        ]);

        $pauseMinutes = (int) ($page->workspace->setting('human_pause_minutes', 30) ?? 30);
        $pauseMinutes = max(0, min(1440, $pauseMinutes));
        if ($pauseMinutes > 0) {
            $conversation->update(['human_active_until' => now()->addMinutes($pauseMinutes)]);
        }

        $conversation->update(['last_message_at' => now()]);

        Log::info('thunderbot.human.takeover', [
            'conversation_id' => $conversation->id,
            'pause_minutes' => $pauseMinutes,
        ]);
    }

    protected function customerMessageTime(Conversation $conversation, array $item): \Illuminate\Support\Carbon
    {
        $ts = $item['timestamp'] ?? null;
        $eventTime = is_numeric($ts)
            ? \Illuminate\Support\Carbon::createFromTimestampMs((int) $ts)
            : now();

        if ($eventTime->gt(now())) {
            return now();
        }

        $floor = $conversation->last_customer_message_at;
        if ($floor && $eventTime->lt($floor)) {
            return $floor;
        }

        return $eventTime;
    }

    /**
     * Standby channel: while a human owns the thread (Page inbox) we
     * only record what happens - the bot never replies from standby.
     * Customer messages are stored so the inbox stays complete, and
     * replies typed in the Page inbox are stored as out/human.
     */
    protected function handleStandbyItem(Page $page, array $item): void
    {
        if (!isset($item['message'])) {
            return;
        }

        $message = $item['message'];
        $text = $message['text'] ?? null;
        if ($text === null) {
            return;
        }

        $senderId = (string) ($item['sender']['id'] ?? '');

        if ($senderId === $page->page_id) {
            // Echo of a reply sent from the Page inbox (or another app).
            // The echo carries the sending app id; skip our own sends,
            // which were already persisted when they were sent.
            $appId = (string) ($message['app_id'] ?? '');
            if ($appId === '' || $appId === (string) config('messenger.app_id')) {
                return;
            }

            $psid = (string) ($item['recipient']['id'] ?? '');
            if ($psid === '') {
                return;
            }

            $conversation = Conversation::firstOrCreate(
                ['page_id' => $page->id, 'psid' => $psid, 'channel' => $this->channel()],
                ['status' => 'human']
            );
            $conversation->messages()->create([
                'direction' => 'out',
                'sender' => 'human',
                'body' => $text,
                'payload' => ['via' => 'standby', 'mid' => $message['mid'] ?? null],
            ]);
            $conversation->update(['last_message_at' => now()]);

            return;
        }

        if ($senderId === '') {
            return;
        }

        $conversation = Conversation::firstOrCreate(
            ['page_id' => $page->id, 'psid' => $senderId, 'channel' => $this->channel()],
            ['status' => 'human']
        );

        $mid = $message['mid'] ?? null;
        if ($mid && $conversation->messages()->where('payload->mid', $mid)->exists()) {
            return;
        }

        $conversation->messages()->create([
            'direction' => 'in',
            'body' => $text,
            'payload' => ['mid' => $mid, 'raw' => $item],
        ]);
        $conversation->update([
            'last_message_at' => now(),
            'last_customer_message_at' => $this->customerMessageTime($conversation, $item),
        ]);
    }

    /**
     * The single confirmation message — allowed even for opted-out
     * conversations, so it bypasses the suppression gate ($force).
     */
    protected function sendConfirmation(Conversation $conversation, string $text): void
    {
        try {
            $client = $conversation->page->messengerClient()->setConversation($conversation);
            $client->sendText($conversation->psid, $text, [], force: true);
            $conversation->messages()->create([
                'direction' => 'out',
                'sender' => 'bot',
                'body' => $text,
                'payload' => ['via' => 'send_api', 'kind' => 'opt_confirmation'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.opt_confirmation_failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Cancel this conversation's active drip enrollments whose sequence
     * has cancel_on_reply enabled. A human replying means the drip's
     * job is done (or a human took over the thread).
     */
    protected function cancelDripsOnReply(Conversation $conversation): void
    {
        $enrollments = DripEnrollment::where('conversation_id', $conversation->id)
            ->where('status', 'active')
            ->with('sequence')
            ->get();

        foreach ($enrollments as $enrollment) {
            if ($enrollment->sequence && $enrollment->sequence->cancel_on_reply) {
                $enrollment->update(['status' => 'cancelled']);
                Log::info('thunderbot.drip.cancelled_on_reply', [
                    'enrollment_id' => $enrollment->id,
                    'conversation_id' => $conversation->id,
                ]);
            }
        }
    }

    /**
     * Check workspace keyword triggers against the customer message.
     * Returns true when the message was fully handled here (skip AI).
     */
    protected function handleKeywordTrigger(Conversation $conversation, ?string $text): bool
    {
        $workspaceId = $conversation->page->workspace_id ?? null;
        if (!$workspaceId || $text === null || trim($text) === '') {
            return false;
        }

        $trigger = KeywordTrigger::where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->orderByDesc('priority')
            ->orderBy('created_at')
            ->get()
            ->first(fn (KeywordTrigger $t) => $t->matches($text));

        if (!$trigger) {
            return false;
        }

        Log::info('thunderbot.keyword.matched', [
            'trigger_id' => $trigger->id,
            'conversation_id' => $conversation->id,
        ]);

        // Instant canned reply.
        if ($trigger->response_text) {
            try {
                $client = $conversation->page->messengerClient()->setConversation($conversation);
                $client->sendText($conversation->psid, $trigger->response_text);
                $conversation->messages()->create([
                    'direction' => 'out',
                    'sender' => 'bot',
                    'body' => $trigger->response_text,
                    'payload' => ['via' => 'send_api', 'kind' => 'keyword_trigger', 'trigger_id' => $trigger->id],
                ]);
                $conversation->update(['last_message_at' => now()]);
            } catch (\Throwable $e) {
                Log::warning('thunderbot.keyword.send_failed', [
                    'trigger_id' => $trigger->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Drip enrollment (first step fires after its configured delay).
        if ($trigger->drip_sequence_id) {
            $this->enrollInDrip($conversation, $trigger->drip_sequence_id);
        }

        return (bool) $trigger->skip_ai;
    }

    /**
     * Enroll a conversation in a drip sequence (idempotent per
     * sequence+conversation) and schedule its first step.
     */
    protected function enrollInDrip(Conversation $conversation, string $sequenceId): void
    {
        $enrollment = DripEnrollment::firstOrCreate(
            ['drip_sequence_id' => $sequenceId, 'conversation_id' => $conversation->id],
            ['status' => 'active', 'current_step' => 0]
        );

        if ($enrollment->status !== 'active') {
            return;
        }

        $firstStep = $enrollment->sequence?->steps()->orderBy('step_order')->first();
        if (!$firstStep) {
            $enrollment->update(['status' => 'completed']);
            return;
        }

        SendDripStep::dispatch($enrollment->id)->delay(now()->addMinutes($firstStep->delay_minutes));
        Log::info('thunderbot.drip.enrolled', [
            'enrollment_id' => $enrollment->id,
            'sequence_id' => $sequenceId,
        ]);
    }

    /**
     * First image attachment URL in a message, if any.
     */
    protected function firstImageAttachmentUrl(array $message): ?string
    {
        foreach ($message['attachments'] ?? [] as $attachment) {
            if (($attachment['type'] ?? '') === 'image' && ! empty($attachment['payload']['url'])) {
                return (string) $attachment['payload']['url'];
            }
        }

        return null;
    }

    /**
     * A customer sent a photo: download it, store it, and dispatch vision
     * matching. The MatchProductImage job owns the reply.
     */
    protected function handleImageMessage(Page $page, Conversation $conversation, array $message, string $imageUrl, ?string $mid): void
    {
        $relPath = null;
        $publicUrl = null;

        try {
            $response = Http::timeout(30)->get($imageUrl);
            if ($response->failed()) {
                throw new \RuntimeException('download HTTP '.$response->status());
            }
            $contentType = $response->header('Content-Type', 'image/jpeg');
            $ext = match (true) {
                str_contains($contentType, 'png') => 'png',
                str_contains($contentType, 'webp') => 'webp',
                str_contains($contentType, 'gif') => 'gif',
                default => 'jpg',
            };
            $relPath = 'chat-images/'.$page->workspace_id.'/'.(string) Str::uuid().'.'.$ext;
            Storage::disk('public')->put($relPath, $response->body());
            $publicUrl = url('storage/'.$relPath);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.image.download_failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($publicUrl) {
            $inbound = $mid
                ? $conversation->messages()->where('payload->mid', $mid)->first()
                : $conversation->messages()->latest('created_at')->first();
            $inbound?->update(['payload' => array_merge($inbound->payload ?? [], ['image_url' => $publicUrl])]);
        }

        if (! $relPath) {
            try {
                $page->messengerClient()->setConversation($conversation)->sendText(
                    $conversation->psid,
                    'দুঃখিত, আপনার পাঠানো ছবিটা ডাউনলোড করতে পারিনি। পণ্যের নাম লিখে পাঠান।'
                );
            } catch (\Throwable $e) {
                Log::warning('thunderbot.image.download_reply_failed', ['error' => $e->getMessage()]);
            }

            return;
        }

        $match = ProductImageMatch::create([
            'workspace_id' => $page->workspace_id,
            'conversation_id' => $conversation->id,
            'image_path' => $relPath,
            'image_url' => $publicUrl,
            'status' => 'pending',
        ]);

        MatchProductImage::dispatch($match->id);
        Log::info('thunderbot.image.received', ['match_id' => $match->id]);
    }
}
