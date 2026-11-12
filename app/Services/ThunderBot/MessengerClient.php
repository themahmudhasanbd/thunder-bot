<?php

namespace App\Services\ThunderBot;

use App\Models\Conversation;
use App\Models\Page;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Meta Messenger Send API client. Token comes from the page row
 * (decrypted per-page token — multi-tenant safe).
 *
 * 24h-window + opt-out enforcement: bind a Conversation via setConversation()
 * and send() suppresses (without throwing) when the customer opted out or
 * their last message is older than 24h. Returns ['suppressed' => true,
 * 'reason' => ...] in that case. Pass $force = true for the single
 * opt-out/opt-in confirmation message, which Meta allows.
 */
class MessengerClient
{
    protected ?Conversation $conversation = null;

    public function __construct(protected Page $page) {}

    public function setConversation(?Conversation $conversation): static
    {
        $this->conversation = $conversation;

        return $this;
    }

    /**
     * Graph node to send through: the linked Instagram business account
     * for Instagram conversations, the Page otherwise.
     */
    protected function senderNodeId(): string
    {
        if (($this->conversation?->channel ?? 'messenger') === 'instagram'
            && ! empty($this->page->instagram_id)) {
            return (string) $this->page->instagram_id;
        }

        return (string) $this->page->page_id;
    }

    public function sendText(string $psid, string $text, array $quickReplies = [], bool $force = false): array
    {
        $message = ['text' => $text];

        if (!empty($quickReplies)) {
            $message['quick_replies'] = $this->formatQuickReplies($quickReplies);
        }

        return $this->send($psid, $message, $force);
    }

    /**
     * Generic-template carousel of product cards.
     * Each product: id, name, price, original_price?, image_url?
     */
    public function sendProductCarousel(string $psid, array $products, array $quickReplies = []): array
    {
        $elements = [];
        foreach (array_slice($products, 0, 10) as $p) {
            $price = (float) ($p['price'] ?? 0);
            $symbol = $p['currency'] ?? '৳';
            $subtitle = $symbol.number_format($price);
            if (!empty($p['original_price']) && (float) $p['original_price'] > $price) {
                $subtitle .= ' (was '.$symbol.number_format((float) $p['original_price']).')';
            }
            if (!empty($p['category'])) {
                $subtitle .= ' · '.ucfirst((string) $p['category']);
            }

            $element = [
                'title' => mb_substr((string) ($p['name'] ?? 'Product'), 0, 80),
                'subtitle' => mb_substr($subtitle, 0, 80),
                'buttons' => [
                    ['type' => 'postback', 'title' => 'Buy Now', 'payload' => 'buy_'.$p['id']],
                    ['type' => 'postback', 'title' => 'Details', 'payload' => 'details_'.$p['id']],
                ],
            ];

            if (!empty($p['image_url'])) {
                $element['image_url'] = $p['image_url'];
            }

            $elements[] = $element;
        }

        if (empty($elements)) {
            throw new \RuntimeException('Cannot send an empty carousel.');
        }

        $message = [
            'attachment' => [
                'type' => 'template',
                'payload' => [
                    'template_type' => 'generic',
                    'elements' => $elements,
                ],
            ],
        ];

        if (!empty($quickReplies)) {
            $message['quick_replies'] = $this->formatQuickReplies($quickReplies);
        }

        return $this->send($psid, $message);
    }

    /**
     * Receipt-template confirmation for a placed order.
     * $order is the create_order tool result: order_number,
     * total_amount, currency, items[], customer[].
     */
    public function sendOrderReceipt(string $psid, array $order): array
    {
        $elements = [];
        foreach (array_slice($order['items'] ?? [], 0, 100) as $line) {
            $elements[] = [
                'title' => mb_substr((string) ($line['name'] ?? 'Item'), 0, 80),
                'quantity' => max((int) ($line['qty'] ?? 1), 1),
                'price' => (float) ($line['line_total'] ?? $line['price'] ?? 0),
            ];
        }

        $total = (float) ($order['total_amount'] ?? $order['total'] ?? 0);

        $payload = [
            'template_type' => 'receipt',
            'recipient_name' => mb_substr((string) ($order['customer']['name'] ?? 'Customer'), 0, 100),
            'order_number' => (string) ($order['order_number'] ?? ''),
            'currency' => $this->isoCurrency($order['currency'] ?? null),
            'payment_method' => 'Cash on Delivery',
            'summary' => [
                'subtotal' => $total,
                'total_cost' => $total,
            ],
        ];

        if (!empty($elements)) {
            $payload['elements'] = $elements;
        }

        return $this->send($psid, [
            'attachment' => ['type' => 'template', 'payload' => $payload],
        ]);
    }

    /**
     * Meta wants an ISO 4217 code; the catalog stores a display
     * symbol (e.g. the taka sign) or a code. Default to BDT.
     */
    protected function isoCurrency(?string $currency): string
    {
        $c = strtoupper(trim((string) $currency));
        if (preg_match('/^[A-Z]{3}$/', $c)) {
            return $c;
        }

        return 'BDT';
    }

    /**
     * Typing indicator — call right before the (slow) AI call so the
     * customer sees the bot is working. Respects suppression rules.
     */
    public function sendTyping(string $psid): array
    {
        $token = $this->page->decrypted_token;

        if (empty($token)) {
            return ['error' => 'no_token'];
        }

        if ($suppressed = $this->checkSuppression()) {
            return $suppressed;
        }

        $version = (string) config('messenger.graph_version', 'v25.0');

        try {
            $response = Http::timeout(10)->post(
                "https://graph.facebook.com/{$version}/{$this->senderNodeId()}/messages",
                [
                    'recipient' => ['id' => $psid],
                    'sender_action' => 'typing_on',
                    'access_token' => $token,
                ]
            );

            if ($response->failed()) {
                Log::warning('thunderbot.typing.failed', [
                    'page_id' => $this->page->page_id,
                    'status' => $response->status(),
                ]);

                return ['error' => 'http_'.$response->status()];
            }

            return $response->json() ?? ['ok' => true];
        } catch (\Throwable $e) {
            Log::warning('thunderbot.typing.failed', ['error' => $e->getMessage()]);

            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Comment-to-DM: send a private reply to a Page post comment.
     * Appears in the commenter's Messenger as a message from the Page.
     * Requires the pages_manage_posts permission on the Page token.
     */
    public function sendPrivateReply(string $commentId, string $message): array
    {
        $token = $this->page->decrypted_token;

        if (empty($token)) {
            return ['error' => 'no_token'];
        }

        $version = (string) config('messenger.graph_version', 'v25.0');

        try {
            $response = Http::timeout(15)->post(
                "https://graph.facebook.com/{$version}/{$commentId}/private_replies",
                [
                    'message' => $message,
                    'access_token' => $token,
                ]
            );

            if ($response->failed()) {
                Log::warning('thunderbot.private_reply.failed', [
                    'page_id' => $this->page->page_id,
                    'comment_id' => $commentId,
                    'status' => $response->status(),
                    'body' => substr((string) $response->body(), 0, 500),
                ]);

                return ['error' => 'http_'.$response->status()];
            }

            return $response->json() ?? ['ok' => true];
        } catch (\Throwable $e) {
            Log::warning('thunderbot.private_reply.failed', ['error' => $e->getMessage()]);

            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Hide or unhide a Page post comment.
     */
    public function setCommentHidden(string $commentId, bool $hidden = true): array
    {
        $token = $this->page->decrypted_token;

        if (empty($token)) {
            return ['error' => 'no_token'];
        }

        $version = (string) config('messenger.graph_version', 'v25.0');

        try {
            $response = Http::timeout(15)->post(
                "https://graph.facebook.com/{$version}/{$commentId}",
                [
                    'is_hidden' => $hidden,
                    'access_token' => $token,
                ]
            );

            if ($response->failed()) {
                Log::warning('thunderbot.comment_hide.failed', [
                    'comment_id' => $commentId,
                    'status' => $response->status(),
                ]);

                return ['error' => 'http_'.$response->status()];
            }

            return $response->json() ?? ['ok' => true];
        } catch (\Throwable $e) {
            Log::warning('thunderbot.comment_hide.failed', ['error' => $e->getMessage()]);

            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Handover protocol: give the thread to the Page inbox
     * (Meta's built-in agent inbox) so a human can pick it up.
     * Best effort - local status is flipped by the caller either way.
     */
    public function passThreadControl(string $psid, ?string $metadata = null): array
    {
        return $this->threadControl('pass_thread_control', $psid, $metadata);
    }

    /**
     * Handover protocol: take the thread back from the current owner.
     */
    public function takeThreadControl(string $psid, ?string $metadata = null): array
    {
        return $this->threadControl('take_thread_control', $psid, $metadata);
    }

    protected function threadControl(string $action, string $psid, ?string $metadata): array
    {
        $token = $this->page->decrypted_token;

        if (empty($token)) {
            return ['error' => 'no_token'];
        }

        $version = (string) config('messenger.graph_version', 'v25.0');

        $body = [
            'recipient' => ['id' => $psid],
            'access_token' => $token,
        ];

        if ($action === 'pass_thread_control') {
            $body['target_app_id'] = (int) config('messenger.page_inbox_app_id', 263902037430900);
        }

        if ($metadata !== null && $metadata !== '') {
            $body['metadata'] = mb_substr($metadata, 0, 1000);
        }

        try {
            $response = Http::timeout(20)->post(
                "https://graph.facebook.com/{$version}/{$this->page->page_id}/{$action}",
                $body
            );

            if ($response->failed()) {
                Log::warning('thunderbot.thread_control.failed', [
                    'page_id' => $this->page->page_id,
                    'action' => $action,
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 500),
                ]);

                return ['error' => 'http_'.$response->status()];
            }

            return $response->json() ?? ['ok' => true];
        } catch (\Throwable $e) {
            Log::warning('thunderbot.thread_control.failed', [
                'page_id' => $this->page->page_id,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);

            return ['error' => $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------
    // Meta Graph helpers (page onboarding / profile management)
    // ------------------------------------------------------------------

    protected function graphBase(): string
    {
        return 'https://graph.facebook.com/'.config('messenger.graph_version', 'v25.0');
    }

    /**
     * Exchange a long-lived user token for this page's page access token.
     * Returns ['page_token' => ..., 'name' => ...].
     */
    public function fetchPageToken(string $userToken): array
    {
        $response = Http::timeout(20)->get("{$this->graphBase()}/{$this->page->page_id}", [
            'fields' => 'access_token,name',
            'access_token' => $userToken,
        ]);

        if ($response->failed()) {
            Log::error('thunderbot.graph.page_token_failed', [
                'page_id' => $this->page->page_id,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 1000),
            ]);
            throw new \RuntimeException('Could not fetch the page access token from Meta.');
        }

        $data = $response->json();
        if (empty($data['access_token'])) {
            throw new \RuntimeException('Meta did not return a page access token.');
        }

        return ['page_token' => $data['access_token'], 'name' => $data['name'] ?? null];
    }

    /**
     * Validate a raw page access token against the Graph API.
     * Returns ['id' => ..., 'name' => ...] for the token's own page.
     * Throws when the token is invalid, expired, or lacks access.
     * Used by the direct (non-OAuth) page-connect path.
     */
    public function validatePageToken(string $token): array
    {
        $response = Http::timeout(20)->get("{$this->graphBase()}/{$this->page->page_id}", [
            'fields' => 'id,name',
            'access_token' => $token,
        ]);

        if ($response->failed()) {
            Log::error('thunderbot.graph.page_token_invalid', [
                'page_id' => $this->page->page_id,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);
            throw new \RuntimeException('The page token is invalid or expired.');
        }

        $data = $response->json();

        return ['id' => $data['id'] ?? null, 'name' => $data['name'] ?? null];
    }

    /**
     * Subscribe the Meta app to this page's messaging webhooks.
     * Best-effort: returns true on success, false otherwise (logged).
     */
    public function subscribeWebhooks(): bool
    {
        return $this->toggleSubscription(true);
    }

    public function unsubscribeWebhooks(): bool
    {
        return $this->toggleSubscription(false);
    }

    protected function toggleSubscription(bool $subscribe): bool
    {
        $token = $this->page->decrypted_token;
        if (empty($token)) {
            return false;
        }

        $url = "{$this->graphBase()}/{$this->page->page_id}/subscribed_apps";

        try {
            $response = $subscribe
                ? Http::timeout(20)->post($url, [
                    'subscribed_fields' => 'messages,messaging_postbacks,feed',
                    'access_token' => $token,
                ])
                : Http::timeout(20)->delete($url, ['access_token' => $token]);

            if ($response->failed()) {
                Log::warning('thunderbot.graph.subscription_failed', [
                    'page_id' => $this->page->page_id,
                    'subscribe' => $subscribe,
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 1000),
                ]);

                return false;
            }

            return (bool) ($response->json('success') ?? true);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.graph.subscription_failed', [
                'page_id' => $this->page->page_id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Read the page's Messenger profile (get-started / menu / ice breakers).
     *
     * NOTE: Meta removed the `greeting` field from the Messenger Profile API
     * (current Graph versions reject it on write and return nothing on read).
     */
    public function getMessengerProfile(): array
    {
        $token = $this->page->decrypted_token;
        if (empty($token)) {
            throw new \RuntimeException('No page access token configured.');
        }

        $response = Http::timeout(20)->get("{$this->graphBase()}/me/messenger_profile", [
            'fields' => 'get_started,persistent_menu,ice_breakers',
            'access_token' => $token,
        ]);

        if ($response->failed()) {
            throw new \RuntimeException('Could not read the Messenger profile (HTTP '.$response->status().').');
        }

        return $response->json('data.0', []);
    }

    /**
     * Push Get Started button, ice breakers, and persistent menu to Meta.
     * $profile: ['ice_breakers' => [{question, payload}], 'persistent_menu' => [{title, payload}]]
     *
     * NOTE: `greeting` is accepted for backwards compatibility but never sent:
     * Meta removed it from the Messenger Profile API (write is rejected with
     * OAuthException #100 on current Graph versions). Ice breakers are the
     * supported replacement for the first-touch welcome UX.
     */
    public function updateMessengerProfile(array $profile): array
    {
        $token = $this->page->decrypted_token;
        if (empty($token)) {
            throw new \RuntimeException('No page access token configured.');
        }

        $payload = ['get_started' => ['payload' => 'GET_STARTED']];

        if (!empty($profile['greeting'])) {
            Log::warning('thunderbot.graph.greeting_unsupported', ['page_id' => $this->page->page_id]);
        }

        if (!empty($profile['ice_breakers']) && is_array($profile['ice_breakers'])) {
            $questions = [];
            foreach (array_slice($profile['ice_breakers'], 0, 4) as $item) {
                if (empty($item['question']) || empty($item['payload'])) {
                    continue;
                }
                $questions[] = [
                    'question' => mb_substr((string) $item['question'], 0, 80),
                    'payload' => mb_substr((string) $item['payload'], 0, 1000),
                ];
            }
            if ($questions !== []) {
                $payload['ice_breakers'] = [[
                    'locale' => 'default',
                    'call_to_actions' => $questions,
                ]];
            }
        }

        if (!empty($profile['persistent_menu']) && is_array($profile['persistent_menu'])) {
            $actions = [];
            foreach (array_slice($profile['persistent_menu'], 0, 3) as $item) {
                if (empty($item['title']) || empty($item['payload'])) {
                    continue;
                }
                $actions[] = [
                    'type' => 'postback',
                    'title' => mb_substr((string) $item['title'], 0, 30),
                    'payload' => mb_substr((string) $item['payload'], 0, 1000),
                ];
            }
            $payload['persistent_menu'] = [[
                'locale' => 'default',
                'composer_input_disabled' => false,
                'call_to_actions' => $actions,
            ]];
        }

        $response = Http::timeout(20)->asJson()->post(
            "{$this->graphBase()}/me/messenger_profile?access_token=".urlencode($token),
            $payload
        );

        if ($response->failed()) {
            Log::error('thunderbot.graph.profile_failed', [
                'page_id' => $this->page->page_id,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 2000),
            ]);
            throw new \RuntimeException('Could not update the Messenger profile (HTTP '.$response->status().').');
        }

        return $response->json() ?? ['result' => 'success'];
    }

    // ------------------------------------------------------------------

    /**
     * 24h-window + opt-out gate. Returns null when sending is allowed,
     * otherwise ['suppressed' => true, 'reason' => ...].
     */
    protected function checkSuppression(): ?array
    {
        $c = $this->conversation;
        if (!$c) {
            return null;
        }

        if ($c->opted_out) {
            Log::info('thunderbot.send.suppressed', [
                'conversation_id' => $c->id,
                'reason' => 'opted_out',
            ]);

            return ['suppressed' => true, 'reason' => 'opted_out'];
        }

        $last = $c->last_customer_message_at;
        if ($last && $last->lt(now()->subHours(24))) {
            Log::info('thunderbot.send.suppressed', [
                'conversation_id' => $c->id,
                'reason' => 'outside_24h_window',
            ]);

            return ['suppressed' => true, 'reason' => 'outside_24h_window'];
        }

        return null;
    }

    protected function formatQuickReplies(array $quickReplies): array
    {
        return array_map(fn (array $qr) => [
            'content_type' => 'text',
            'title' => mb_substr((string) ($qr['title'] ?? ''), 0, 20),
            'payload' => mb_substr((string) ($qr['payload'] ?? ''), 0, 1000),
        ], array_slice($quickReplies, 0, 13));
    }

    protected function send(string $psid, array $message, bool $force = false): array
    {
        $token = $this->page->decrypted_token;

        if (empty($token)) {
            throw new \RuntimeException('No page access token configured for page '.$this->page->page_id.'.');
        }

        if (!$force && ($suppressed = $this->checkSuppression())) {
            return $suppressed;
        }

        $version = (string) config('messenger.graph_version', 'v25.0');

        $response = Http::timeout(20)->post(
            "https://graph.facebook.com/{$version}/{$this->senderNodeId()}/messages",
            [
                'recipient' => ['id' => $psid],
                'messaging_type' => 'RESPONSE',
                'message' => $message,
                'access_token' => $token,
            ]
        );

        if ($response->failed()) {
            Log::error('thunderbot.send_api.failed', [
                'page_id' => $this->page->page_id,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 2000),
            ]);

            throw new \RuntimeException('Send API error (HTTP '.$response->status().').');
        }

        return $response->json() ?? [];
    }
}