<?php

namespace App\Services\ThunderBot;

use App\Models\Conversation;
use Illuminate\Support\Facades\Log;

/**
 * The conversational brain: layered context in, tool loop, reply out,
 * then a cheap memory-extraction pass (AvA-inspired).
 *
 * Fully generic: the product backend is resolved at runtime from the
 * conversation's product source via ProductSourceRegistry. No client
 * names appear anywhere in this class.
 *
 * Test mode (simulate()): runs the exact same pipeline — context, tool
 * loop, tool execution with $test = true — but sends nothing to Messenger
 * and persists nothing. Used by the dashboard playground.
 */
class ThunderBotBrain
{
    public function __construct(protected AiProvider $provider) {}

    /**
     * Handle a free-text inbound message (live path: sends via Messenger).
     */
    public function reply(Conversation $conversation, ?string $userText, array $context = []): void
    {
        // Plan gate: never burn AI budget for a workspace that isn't entitled.
        // aiAllowed() never throws; on internal failure it fails open.
        $planWorkspace = $conversation->page?->workspace;
        if ($planWorkspace && !app(PlanLimitService::class)->aiAllowed($planWorkspace)) {
            Log::warning('thunderbot.plan.limit_hit', ['workspace_id' => $planWorkspace->id]);

            return;
        }

        // Off-hours / holiday gate: may send the away/holiday message (or
        // stay silent in pause mode) and skip the AI entirely.
        if ($this->applyOffHours($conversation)) {
            return;
        }

        $text = trim((string) $userText);
        if ($text === '') {
            $text = '[user sent a message without text]';
        }

        $builder = new ContextBuilder($conversation, $this->provider);
        $messages = $builder->build($text);

        $result = $this->runToolLoop($conversation, $messages, test: false);
        $finalText = $result['text'];

        // Proactive customer memory — cheap extraction pass, best effort.
        // Skipped for synthetic "[...]" context injections and in unit tests.
        if (!app()->runningUnitTests() && !str_starts_with($text, '[')) {
            try {
                (new MemoryExtractor($this->provider))->extractAndStore($conversation, $text, $finalText);
            } catch (\Throwable $e) {
                Log::warning('thunderbot.memory.failed', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Playground / test path: same pipeline, no Messenger sends, no DB
     * writes. Returns ['reply' => string, 'tools_used' => string[]].
     */
    public function simulate(Conversation $conversation, string $message, array $history = []): array
    {
        $text = trim($message) === '' ? '[empty test message]' : trim($message);

        $builder = new ContextBuilder($conversation, $this->provider);
        $messages = $builder->build($text, $history);

        $result = $this->runToolLoop($conversation, $messages, test: true);

        return ['reply' => $result['text'], 'tools_used' => $result['tools']];
    }

    /**
     * Handle a postback payload tap.
     */
    public function handlePostback(Conversation $conversation, string $payload, ?string $title = null): void
    {
        $conversation->loadMissing('page.workspace.productSources');

        // Off-hours / holiday gate applies to postback flows too.
        if ($this->applyOffHours($conversation)) {
            return;
        }

        if ($this->aiMustStaySilent($conversation)) {
            return;
        }
        $client = $conversation->page->messengerClient()->setConversation($conversation);
        $storeName = $conversation->page->workspace->productSources->first()?->name ?? 'our store';

        if (str_starts_with($payload, 'buy_')) {
            $productId = substr($payload, 4);
            $this->reply($conversation,
                "[User tapped 'Buy Now' on product id {$productId}]. Help them complete a cash-on-delivery order: "
                .'if you already know their name, phone and delivery address from this chat, summarize the order and ask for confirmation before calling create_order; '
                .'otherwise ask for the missing details one friendly question at a time.');
            return;
        }

        if (str_starts_with($payload, 'details_')) {
            $productId = substr($payload, 8);
            $adapter = ProductSourceRegistry::adapterFor($this->productSource($conversation));
            $detail = StoreTools::execute('get_product', ['id' => $productId], $adapter, $conversation);
            $product = $detail['product'] ?? null;
            if (!$product) {
                $this->sendText($conversation, $client, "Sorry, I couldn't load that product. Try searching again?");
                return;
            }
            $client->sendProductCarousel($conversation->psid, [$product]);
            $symbol = $product['currency'] ?? '৳';
            $lines = ["*{$product['name']}*", 'Price: '.$symbol.number_format((float) ($product['price'] ?? 0))];
            if (!empty($product['original_price']) && $product['original_price'] > $product['price']) {
                $lines[] = 'Was: '.$symbol.number_format((float) $product['original_price']);
            }
            if (!empty($product['description'])) {
                $lines[] = mb_substr($product['description'], 0, 300);
            }
            $this->sendText($conversation, $client, implode("\n", $lines), [
                ['title' => 'Buy Now', 'payload' => 'buy_'.$product['id']],
                ['title' => 'Talk to human', 'payload' => 'human_handoff'],
            ]);
            return;
        }

        switch ($payload) {
            case 'get_started':
                $welcomeSetting = trim((string) ($conversation->page->workspace?->setting('welcome_message') ?? ''));
                $greeting = $welcomeSetting !== ''
                    ? $welcomeSetting
                    : "Welcome to {$storeName}! 🛍️\nI can help you find products, check prices, place a cash-on-delivery order, or track your order.\nWhat are you looking for today?";
                $this->sendText($conversation, $client,
                    $greeting,
                    [
                        ['title' => 'Browse products', 'payload' => 'browse'],
                        ['title' => 'Track order', 'payload' => 'track_order'],
                    ]);
                return;
            case 'browse':
                $this->reply($conversation, '[User tapped Browse products] Show popular categories and a few featured products.');
                return;
            case 'track_order':
                $this->sendText($conversation, $client, 'Sure! Please send your order number or the phone number you ordered with.');
                return;
            case 'human_handoff':
                StoreTools::execute(
                    'handoff_to_human',
                    ['reason' => 'Customer tapped "Talk to human"'],
                    ProductSourceRegistry::adapterFor($this->productSource($conversation)),
                    $conversation
                );
                $this->sendText($conversation, $client, "Got it — I've notified our team. Someone will reply here shortly. 🙏");
                return;
            default:
                Log::info('thunderbot.postback.unknown', ['payload' => $payload]);
                $this->reply($conversation, "[User tapped a button: '{$title}' (payload: {$payload})] Respond helpfully.");
        }
    }

    // ------------------------------------------------------------------

    /**
     * The store's configured order fields (config.order_fields), or null
     * for the default (name/phone/address all required).
     */
    protected function orderFields(Conversation $conversation): ?array
    {
        $config = $this->productSource($conversation)?->config ?? [];

        return is_array($config['order_fields'] ?? null) ? $config['order_fields'] : null;
    }

    protected function productSource(Conversation $conversation): ?\App\Models\ProductSource
    {
        return $conversation->page->workspace->productSources->first();
    }

    /**
     * Run the provider tool loop.
     * Returns ['text' => final assistant text, 'tools' => used tool names].
     * In test mode nothing is sent or persisted.
     */
    protected function runToolLoop(Conversation $conversation, array $messages, bool $test = false): array
    {
        if (!$test && $this->aiMustStaySilent($conversation)) {
            return ['text' => '', 'tools' => []];
        }

        $adapter = ProductSourceRegistry::adapterFor($this->productSource($conversation));
        $tools = StoreTools::definitions($this->orderFields($conversation));
        $maxIterations = (int) config('messenger.max_tool_iterations', 3);
        $aiOptions = $this->aiOptions($conversation);
        $carouselProducts = [];
        $toolsUsed = [];
        $createdOrder = null;
        $finalText = null;

        $client = $test ? null : $conversation->page->messengerClient()->setConversation($conversation);

        try {
            // Typing indicator before the slow AI call (live only, best effort).
            if ($client) {
                try {
                    $client->sendTyping($conversation->psid);
                } catch (\Throwable $e) {
                    Log::debug('thunderbot.typing.skipped', ['error' => $e->getMessage()]);
                }
            }

            for ($i = 0; $i < $maxIterations; $i++) {
                $result = $this->provider->chat($messages, $tools, $aiOptions);
                if (!$test) {
                    AiUsageTracker::logResult($conversation, $result, 'chat');
                }
                $messages[] = $result->rawMessage;

                if (empty($result->toolCalls)) {
                    $finalText = $result->content;
                    break;
                }

                foreach ($result->toolCalls as $tc) {
                    $toolsUsed[] = $tc['name'];
                    $toolResult = StoreTools::execute($tc['name'], $tc['arguments'], $adapter, $conversation, $test);

                    if ($tc['name'] === 'search_products' && !empty($toolResult['products'])) {
                        $carouselProducts = $toolResult['products'];
                    }

                    if (in_array($tc['name'], ['create_order', 'create_cod_order'], true) && !empty($toolResult['order_number'])) {
                        $createdOrder = $toolResult;
                    }

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $tc['id'],
                        'content' => json_encode($toolResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ];
                }

                $finalText = $result->content;
            }
        } catch (\Throwable $e) {
            Log::error('thunderbot.brain.failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
            // Telegram AI-failure alert — best effort, never throws.
            try {
                $workspace = $conversation->page->workspace ?? null;
                if ($workspace) {
                    TelegramNotifier::notifyAiFailure($workspace, 'conversation ' . $conversation->id, $e->getMessage());
                }
            } catch (\Throwable $te) {
                Log::warning('thunderbot.brain.telegram_failed', ['error' => $te->getMessage()]);
            }
        }

        $finalText = trim((string) $finalText);
        if ($finalText === '') {
            // Store-configured fallback reply, else the generic one.
            $conversation->loadMissing('page.workspace');
            $fallbackSetting = trim((string) ($conversation->page?->workspace?->setting('fallback_message') ?? ''));
            $finalText = $fallbackSetting !== ''
                ? $fallbackSetting
                : "Sorry, I'm having trouble right now. Please try again in a moment, or tap 'Talk to human' and our team will help. 🙏";
        }

        if ($test) {
            return ['text' => $finalText, 'tools' => array_values(array_unique($toolsUsed))];
        }

        if (!empty($carouselProducts)) {
            try {
                $sendResult = $client->sendProductCarousel($conversation->psid, $carouselProducts, [
                    ['title' => 'Track order', 'payload' => 'track_order'],
                    ['title' => 'Talk to human', 'payload' => 'human_handoff'],
                ]);
                if (!($sendResult['suppressed'] ?? false)) {
                    $this->recordOutbound($conversation, $sendResult, ['via' => 'send_api', 'kind' => 'carousel', 'count' => count($carouselProducts)], null);
                }
            } catch (\Throwable $e) {
                Log::warning('thunderbot.carousel.failed', ['error' => $e->getMessage()]);
            }
        }

        if (!empty($createdOrder)) {
            try {
                $receiptResult = $client->sendOrderReceipt($conversation->psid, $createdOrder);
                if (!($receiptResult['suppressed'] ?? false)) {
                    $this->recordOutbound($conversation, $receiptResult, ['via' => 'send_api', 'kind' => 'receipt', 'order_number' => $createdOrder['order_number']], null);
                }
            } catch (\Throwable $e) {
                Log::warning('thunderbot.receipt.failed', ['error' => $e->getMessage()]);
            }
        }

        $this->sendText($conversation, $client, $finalText);

        return ['text' => $finalText, 'tools' => array_values(array_unique($toolsUsed))];
    }

    /**
     * Persist an outbound message. Stores Meta's message_id as payload.mid so
     * later echo webhooks can tell our bot's messages apart from a human
     * admin's messages in the same chat.
     */
    protected function recordOutbound(Conversation $conversation, array $sendResult, array $payload, ?string $body): void
    {
        if (!empty($sendResult['message_id'])) {
            $payload['mid'] = $sendResult['message_id'];
        }
        $conversation->messages()->create([
            'direction' => 'out',
            'sender' => 'bot',
            'body' => $body,
            'payload' => $payload,
        ]);
    }

    /**
     * Per-workspace AI sampling overrides for the chat provider.
     * Falls back to the provider defaults when unset.
     */
    protected function aiOptions(Conversation $conversation): array
    {
        $conversation->loadMissing('page.workspace');
        $workspace = $conversation->page?->workspace;
        if (!$workspace) {
            return [];
        }

        $temperature = (float) $workspace->setting('ai_temperature', 0.4);
        $maxTokens = (int) $workspace->setting('ai_max_tokens', 800);

        return [
            'temperature' => max(0.0, min(2.0, $temperature)),
            'max_tokens' => max(100, min(4000, $maxTokens)),
        ];
    }

    /**
     * Off-hours / holiday gate. Returns true when the message was handled
     * here (away/holiday message sent, or pause mode = stay silent) and
     * the AI must not run. Fail-open: without a workspace or schedule the
     * bot replies normally.
     */
    protected function applyOffHours(Conversation $conversation): bool
    {
        $conversation->loadMissing('page.workspace');
        $workspace = $conversation->page?->workspace;
        if (!$workspace) {
            return false;
        }

        $state = OffHoursGuard::state($workspace);
        if ($state === null) {
            return false;
        }

        if ($state === OffHoursGuard::MODE_PAUSE) {
            Log::info('thunderbot.offhours.paused', [
                'conversation_id' => $conversation->id,
                'workspace_id' => $workspace->id,
            ]);

            return true;
        }

        $message = $state === 'holiday'
            ? OffHoursGuard::holidayMessage($workspace)
            : OffHoursGuard::awayMessage($workspace);

        try {
            $client = $conversation->page->messengerClient()->setConversation($conversation);
            $this->sendText($conversation, $client, $message);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.offhours.send_failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
        }

        Log::info('thunderbot.offhours.replied', [
            'conversation_id' => $conversation->id,
            'workspace_id' => $workspace->id,
            'state' => $state,
        ]);

        return true;
    }

    /**
     * True when the AI must stay silent: handed off, opted out, or a human
     * admin is currently active in this chat.
     */
    protected function aiMustStaySilent(Conversation $conversation): bool
    {
        if ($conversation->opted_out || $conversation->status === 'human') {
            return true;
        }
        if ($conversation->humanActive()) {
            Log::info('thunderbot.ai.paused_human_active', ['conversation_id' => $conversation->id]);

            return true;
        }

        return false;
    }

    protected function sendText(Conversation $conversation, MessengerClient $client, string $text, array $quickReplies = []): void
    {
        // Messenger text limit is 2000 chars — chunk long replies.
        $chunks = [];
        $remaining = $text;
        while (mb_strlen($remaining) > 2000) {
            $cut = mb_strrpos(mb_substr($remaining, 0, 2000), "\n") ?: 2000;
            $chunks[] = mb_substr($remaining, 0, $cut);
            $remaining = ltrim(mb_substr($remaining, $cut));
        }
        $chunks[] = $remaining;

        foreach ($chunks as $i => $chunk) {
            $qr = ($i === count($chunks) - 1) ? $quickReplies : [];
            try {
                $result = $client->sendText($conversation->psid, $chunk, $qr);
            } catch (\Throwable $e) {
                Log::error('thunderbot.send.failed', [
                    'conversation_id' => $conversation->id,
                    'error' => $e->getMessage(),
                ]);
                break;
            }
            if ($result['suppressed'] ?? false) {
                Log::info('thunderbot.send.suppressed_skip_persist', [
                    'conversation_id' => $conversation->id,
                    'reason' => $result['reason'] ?? 'unknown',
                ]);
                break;
            }
            $this->recordOutbound($conversation, $result, ['via' => 'send_api', 'kind' => 'text'], $chunk);
        }
    }
}
