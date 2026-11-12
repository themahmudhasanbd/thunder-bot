<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Jobs\ProcessCommentEvent;
use App\Jobs\ProcessMessengerEvent;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Log;

class MessengerWebhookController extends Controller
{
    /** Meta webhook verification handshake. */
    public function verify(Request $request)
    {
        $mode = $request->query('hub_mode');
        $token = (string) $request->query('hub_verify_token', '');
        $challenge = $request->query('hub_challenge');

        $expected = (string) config('messenger.verify_token');

        if ($mode === 'subscribe' && $token !== '' && $expected !== '' && hash_equals($expected, $token)) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * Inbound Messenger events: verify signature, dedupe by event key,
     * dispatch job, ack fast. No AI here.
     */
    public function handle(Request $request)
    {
        $secret = (string) config('messenger.app_secret', '');
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if ($secret !== '') {
            $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);
            if ($signature === '' || ! hash_equals($expected, $signature)) {
                Log::warning('messenger.webhook.invalid_signature');
                return response('Forbidden', 403);
            }
        } else {
            Log::warning('messenger.webhook.no_app_secret_configured');
        }

        $payload = $request->json()->all() ?? [];

        // Instagram DM groundwork: IG events arrive with object=instagram and
        // entry.id = the linked IG business account id. Tag the channel so
        // downstream jobs stay channel-aware.
        $payload['_channel'] = ($payload['object'] ?? 'page') === 'instagram' ? 'instagram' : 'messenger';

        Log::channel('messenger')->info('webhook event received', [
            'entries' => count($payload['entry'] ?? []),
        ]);

        if ($this->isDuplicate($payload)) {
            return response()->json(['status' => 'EVENT_DUPLICATE'], 200);
        }

        if ($this->hasFeedChanges($payload)) {
            ProcessCommentEvent::dispatch($payload);
        }

        $delaySeconds = $this->replyDelaySeconds($payload);
        if ($delaySeconds > 0) {
            ProcessMessengerEvent::dispatch($payload)->delay(now()->addSeconds($delaySeconds));
        } else {
            ProcessMessengerEvent::dispatch($payload);
        }

        return response('EVENT_RECEIVED', 200);
    }

    /**
     * Reply delay (seconds) for customer messages, from the workspace's
     * `reply_delay_seconds` setting. Echoes, postbacks and receipts are
     * never delayed — only inbound customer text waits, so a human admin
     * gets a window to jump in first.
     */
    protected function replyDelaySeconds(array $payload): int
    {
        $hasCustomerMessage = false;
        $pageId = null;
        foreach ($payload['entry'] ?? [] as $entry) {
            $pageId = $pageId ?? (string) ($entry['id'] ?? '');
            foreach ($entry['messaging'] ?? [] as $item) {
                $message = $item['message'] ?? null;
                if (!$message || !empty($message['is_echo'])) {
                    continue;
                }
                $senderId = (string) ($item['sender']['id'] ?? '');
                if ($senderId === '' || $senderId === (string) ($entry['id'] ?? '')) {
                    continue;
                }
                if (isset($message['text']) || isset($item['postback'])) {
                    $hasCustomerMessage = true;
                    break 2;
                }
            }
        }

        if (!$hasCustomerMessage || $pageId === '') {
            return 0;
        }

        $page = $this->resolvePage($pageId, $payload['_channel'] ?? 'messenger');
        $delay = (int) ($page?->workspace?->setting('reply_delay_seconds', 0) ?? 0);

        return max(0, min(300, $delay));
    }

    /**
     * Payload-level idempotency: one stable key per (entry, messaging item).
     * Returns true when every key was seen before (Meta redelivery).
     */
    /**
     * Whether the payload carries Page feed changes (post/reaction/comment
     * webhooks) alongside — or instead of — messaging events.
     */
    protected function hasFeedChanges(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? '') === 'feed') {
                    return true;
                }
            }
        }

        return false;
    }

    protected function isDuplicate(array $payload): bool
    {
        $keys = [];
        foreach ($payload['entry'] ?? [] as $entry) {
            $entryId = (string) ($entry['id'] ?? '');
            foreach ($entry['messaging'] ?? [] as $item) {
                $mid = $item['message']['mid'] ?? null;
                if ($mid) {
                    $suffix = 'mid:'.$mid;
                } else {
                    $type = isset($item['postback']) ? 'postback'
                        : (isset($item['delivery']) ? 'delivery'
                        : (isset($item['read']) ? 'read' : 'other'));
                    $suffix = $type.':'.($item['sender']['id'] ?? '').':'.($item['timestamp'] ?? '');
                }
                $keys[] = $entryId.':'.$suffix;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? '') === 'feed') {
                    $commentId = $change['value']['comment_id'] ?? null;
                    if ($commentId) {
                        $keys[] = $entryId.':comment:'.$commentId;
                    }
                }
            }
        }

        if ($keys === []) {
            return false;
        }

        $seen = WebhookEvent::whereIn('event_key', $keys)->pluck('event_key')->all();
        $fresh = array_diff($keys, $seen);

        if ($fresh === []) {
            Log::info('messenger.webhook.duplicate_suppressed', ['keys' => $keys]);

            return true;
        }

        $now = now();
        foreach ($fresh as $key) {
            WebhookEvent::insertOrIgnore(['event_key' => $key, 'created_at' => $now]);
        }

        return false;
    }

    /**
     * Resolve the workspace page for a webhook entry id.
     * Messenger entries carry the Page id; Instagram entries carry the
     * linked IG business account id (pages.instagram_id).
     */
    protected function resolvePage(string $entryId, string $channel): ?\App\Models\Page
    {
        return $channel === 'instagram'
            ? \App\Models\Page::where('instagram_id', $entryId)->first()
            : \App\Models\Page::where('page_id', $entryId)->first();
    }
}
