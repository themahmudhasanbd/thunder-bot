<?php

namespace App\Services\ThunderBot;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\UnansweredQuestion;
use App\Mail\HandoffRequestedMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The AI function tools Thunder Bot exposes to the model.
 *
 * Tool schemas and dispatch are fully generic: data tools delegate to the
 * workspace's ProductSourceAdapter (resolved at runtime from the
 * conversation's product source); handoff_to_human and flag_unanswered are
 * pipeline-level. No client-specific naming anywhere in this class.
 *
 * Tool definitions follow the OpenAI function-calling format.
 *
 * Test mode ($test = true, used by the dashboard playground): the same
 * pipeline runs, but nothing is persisted — order creation returns a
 * dry-run preview, handoff/unanswered writes are skipped.
 */
class StoreTools
{
    /**
     * The create_order tool with a customer schema built from the store's
     * configured order fields. The description tells the AI exactly which
     * fields it must collect before calling the tool.
     */
    protected static function createOrderDefinition(?array $orderFields): array
    {
        $required = [];
        foreach (['name', 'phone', 'address'] as $field) {
            if (($orderFields[$field] ?? 'required') === 'required') {
                $required[] = $field;
            }
        }

        $asked = count($required) === 3
            ? 'name, phone and delivery address'
            : implode(', ', $required);

        return [
            'type' => 'function',
            'function' => [
                'name' => 'create_order',
                'description' => "Create a cash-on-delivery order. Call ONLY after the customer confirmed the items AND gave {$asked}. Present the returned order summary (order number, total) to the customer.",
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'description' => 'One entry per product',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'string'],
                                    'qty' => ['type' => 'integer', 'description' => 'Quantity, default 1'],
                                ],
                                'required' => ['product_id'],
                            ],
                        ],
                        'customer' => [
                            'type' => 'object',
                            'properties' => [
                                'name' => ['type' => 'string'],
                                'phone' => ['type' => 'string'],
                                'address' => ['type' => 'string'],
                            ],
                            'required' => $required,
                        ],
                        'coupon_code' => ['type' => 'string', 'description' => 'Optional coupon code the customer gave. The order FAILS if the code is invalid — call validate_coupon first and tell the customer why.'],
                    ],
                    'required' => ['items', 'customer'],
                ],
            ],
        ];
    }

    /**
     * Tool schemas for the AI. $orderFields is the store's configured
     * order fields (config.order_fields: name|phone|address => required|optional).
     * Null = default: name, phone and address all required (backward compatible).
     */
    public static function definitions(?array $orderFields = null): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'search_products',
                    'description' => 'Search the store catalog for products matching a query (name, category or brand). Returns id, name, price, image and category for up to `limit` matches.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'Search text, e.g. "automatic watch", "cotton", "gift"'],
                            'limit' => ['type' => 'integer', 'description' => 'Max results (default 5, max 10)'],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_product',
                    'description' => 'Get full details of one product by its id: price, original price, description, images, category, brand, stock.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'description' => 'Product id from search_products'],
                        ],
                        'required' => ['id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_categories',
                    'description' => 'List the store product categories.',
                    'parameters' => ['type' => 'object', 'properties' => new \stdClass()],
                ],
            ],
            self::createOrderDefinition($orderFields),            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_cod_order',
                    'description' => 'DEPRECATED — use create_order. Create a cash-on-delivery order for a single product. Call ONLY when the customer confirmed the product AND gave name, phone and delivery address.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'string'],
                            'quantity' => ['type' => 'integer', 'description' => 'Default 1'],
                            'customer_name' => ['type' => 'string'],
                            'customer_phone' => ['type' => 'string', 'description' => 'Customer phone number'],
                            'shipping_address' => ['type' => 'string', 'description' => 'Full delivery address'],
                        ],
                        'required' => ['product_id', 'customer_name', 'customer_phone', 'shipping_address'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'track_order',
                    'description' => 'Look up an order by order number (e.g. TB-1042) or customer phone number. Returns status and items.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'Order number or phone number'],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'request_advance_payment',
                    'description' => 'Create an advance-payment request (bKash/Nagad/Rocket) for an order and get the pay link + instructions. Call when the customer agrees to pay an advance (e.g. 100-200 taka) to confirm their order. Send the returned instructions text (including the pay link) to the customer verbatim.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'order_number' => ['type' => 'string', 'description' => 'Order number, e.g. TB-1042'],
                            'amount' => ['type' => 'number', 'description' => 'Advance amount in BDT. Default: 200'],
                            'provider' => ['type' => 'string', 'description' => 'bkash, nagad or rocket. Default: store default'],
                        ],
                        'required' => ['order_number'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'flag_unanswered',
                    'description' => 'Flag a customer question you could not answer (not in the catalog, knowledge base or tools) so the store team can follow up. Call it, then tell the customer the team will get back to them.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'question' => ['type' => 'string', 'description' => 'The customer question, quoted as closely as possible'],
                        ],
                        'required' => ['question'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'handoff_to_human',
                    'description' => 'Hand the conversation to a human agent. Use when the customer explicitly asks for a human, or the request is beyond your tools (complaints, complex issues).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'reason' => ['type' => 'string', 'description' => 'Short reason for the handoff'],
                        ],
                        'required' => ['reason'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'validate_coupon',
                    'description' => 'Check whether a coupon code is valid for this store. Call it when the customer mentions a coupon/discount code (e.g. "EID20 use korte chai", "coupon ase?") BEFORE creating the order, so you can tell them the discount or why the code does not work. Validation only — the discount is applied when the order is created with coupon_code.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'code' => ['type' => 'string', 'description' => 'Coupon code the customer gave'],
                            'order_total' => ['type' => 'number', 'description' => 'Current order subtotal in taka, if known'],
                        ],
                        'required' => ['code'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Execute a tool call against the workspace's adapter.
     * Always returns a JSON-serializable array.
     */
    public static function execute(
        string $name,
        array $args,
        ?ProductSourceAdapter $adapter,
        Conversation $conversation,
        bool $test = false
    ): array {
        if ($adapter) {
            $adapter->setConversation($conversation);
        }

        try {
            $result = match ($name) {
                'search_products' => self::withAdapter($adapter, fn () => $adapter->searchProducts(
                    (string) ($args['query'] ?? ''),
                    min(max((int) ($args['limit'] ?? 5), 1), 10)
                )),
                'get_product' => self::withAdapter($adapter, function () use ($adapter, $args) {
                    $product = $adapter->getProduct((string) ($args['id'] ?? ''));

                    return $product ? ['product' => $product] : ['error' => 'Product not found.'];
                }),
                'get_categories' => self::withAdapter($adapter, fn () => ['categories' => $adapter->getCategories()]),
                'create_order' => self::withAdapter($adapter, fn () => $adapter->createOrder([
                    'items' => $args['items'] ?? [],
                    'customer' => $args['customer'] ?? [],
                    'coupon_code' => (string) ($args['coupon_code'] ?? ''),
                ], $test)),
                'create_cod_order' => self::withAdapter($adapter, fn () => $adapter->createOrder([
                    'items' => [[
                        'product_id' => (string) ($args['product_id'] ?? ''),
                        'qty' => (int) ($args['quantity'] ?? 1),
                    ]],
                    'customer' => [
                        'name' => (string) ($args['customer_name'] ?? ''),
                        'phone' => (string) ($args['customer_phone'] ?? ''),
                        'address' => (string) ($args['shipping_address'] ?? ''),
                    ],
                    'coupon_code' => (string) ($args['coupon_code'] ?? ''),
                ], $test)),
                'validate_coupon' => self::validateCoupon($args, $conversation),
                'track_order' => self::trackOrder($args, $conversation),
                'request_advance_payment' => self::requestAdvancePayment($args, $conversation, $test),
                'flag_unanswered' => self::flagUnanswered($args, $conversation, $test),
                'handoff_to_human' => self::handoffToHuman($args, $conversation, $test),
                default => ['error' => "Unknown tool: {$name}"],
            };

            self::trackCart($name, $args, $result, $conversation, $test);

            return $result;
        } catch (\Throwable $e) {
            Log::warning('thunderbot.tool.failed', ['tool' => $name, 'error' => $e->getMessage()]);

            return ['error' => 'Tool failed: '.$e->getMessage()];
        }
    }

    /**
     * Abandoned-cart tracking: product views build the cart session, partial
     * customer info is recorded, and a completed order closes it. Never
     * throws — cart tracking must not break the chat pipeline.
     */
    /**
     * Validate a coupon code for the conversation's workspace (no side effects).
     */
    protected static function validateCoupon(array $args, Conversation $conversation): array
    {
        $workspaceId = $conversation->page?->workspace_id;
        if (!$workspaceId) {
            return ['ok' => false, 'reason' => 'No workspace context.'];
        }
        $code = trim((string) ($args['code'] ?? ''));
        $subtotal = (float) ($args['order_total'] ?? 0);

        $preview = CouponService::preview($workspaceId, $code, $subtotal);
        if (!$preview['ok']) {
            return ['ok' => false, 'reason' => $preview['reason']];
        }
        $coupon = $preview['coupon'];

        return [
            'ok' => true,
            'code' => $coupon->code,
            'discount_label' => $coupon->discountLabel(),
            'discount_amount' => $preview['discount'],
            'min_order_amount' => (float) $coupon->min_order_amount,
        ];
    }

    protected static function trackCart(
        string $name,
        array $args,
        array $result,
        Conversation $conversation,
        bool $test
    ): void {
        if ($test) {
            return;
        }

        try {
            if ($name === 'get_product' && isset($result['product']) && is_array($result['product'])) {
                CartTracker::touchProduct($conversation, $result['product']);
            }

            if (in_array($name, ['create_order', 'create_cod_order'], true)) {
                $customer = $args['customer'] ?? [];
                if (!is_array($customer) || $customer === []) {
                    // create_cod_order passes flat args.
                    $customer = [
                        'name' => $args['customer_name'] ?? '',
                        'phone' => $args['customer_phone'] ?? '',
                    ];
                }
                $name_ = trim((string) ($customer['name'] ?? ''));
                $phone = trim((string) ($customer['phone'] ?? ''));
                if ($name_ !== '' || $phone !== '') {
                    CartTracker::recordCustomer($conversation, ['name' => $name_, 'phone' => $phone]);
                }

                if (($result['ok'] ?? false) === true
                    && empty($result['dry_run'])
                    && isset($result['order_number'])) {
                    CartTracker::markOrdered($conversation);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('thunderbot.cart.track_failed', ['error' => $e->getMessage()]);
        }
    }

    protected static function withAdapter(?ProductSourceAdapter $adapter, callable $fn): array
    {
        if (!$adapter) {
            return ['error' => 'No product source is connected for this store yet.'];
        }

        return $fn();
    }

    /**
     * Order tracking reads the workspace's orders table directly —
     * adapter-independent, works for chat and dashboard-created orders.
     */
    /**
     * Create an advance payment request for an order. The AI sends the
     * returned instructions (MFS number + pay link) to the customer.
     */
    protected static function requestAdvancePayment(array $args, Conversation $conversation, bool $test): array
    {
        $orderNumber = trim((string) ($args['order_number'] ?? ''));
        if ($orderNumber === '') {
            return ['error' => 'Give me the order number to request advance payment for.'];
        }

        $order = Order::where('order_number', $orderNumber)
            ->where('workspace_id', $conversation->page->workspace_id)
            ->first();
        if (!$order) {
            return ['error' => "Order {$orderNumber} not found."];
        }

        if ($test) {
            return ['dry_run' => true, 'message' => "Would create a ৳200 advance request for {$orderNumber}."];
        }

        try {
            $paymentRequest = PaymentService::createRequest(
                $conversation->page->workspace_id,
                (float) ($args['amount'] ?? 200),
                isset($args['provider']) ? (string) $args['provider'] : null,
                $order,
                $conversation->id,
            );
        } catch (\InvalidArgumentException $e) {
            return ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            Log::warning('thunderbot.payment.request_failed', ['error' => $e->getMessage()]);

            return ['error' => 'Could not create the payment request.'];
        }

        return [
            'pay_url' => $paymentRequest->payUrl(),
            'instructions' => PaymentService::instructionText($paymentRequest),
            'amount' => $paymentRequest->amount,
            'provider' => $paymentRequest->provider,
        ];
    }

    protected static function trackOrder(array $args, Conversation $conversation): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            return ['error' => 'Give me an order number or phone number to look up.'];
        }

        $workspaceId = $conversation->page?->workspace_id;
        if (!$workspaceId) {
            return ['error' => 'No workspace context.'];
        }

        $digits = preg_replace('/\D+/', '', $query);

        $order = Order::where('workspace_id', $workspaceId)
            ->whereRaw('UPPER(order_number) = ?', [mb_strtoupper($query)])
            ->latest('created_at')
            ->first();

        if (!$order && $digits !== '') {
            $candidates = Order::where('workspace_id', $workspaceId)->latest('created_at')->limit(200)->get();
            $order = $candidates->first(
                fn ($o) => preg_replace('/\D+/', '', (string) $o->customer_phone) === $digits
            );
        }

        if (!$order) {
            return ['error' => 'No order found.'];
        }

        return ['order' => [
            'order_number' => $order->order_number,
            'status' => $order->status,
            'total_amount' => (float) $order->total,
            'currency' => $order->currency,
            'customer_name' => $order->customer_name,
            'items' => $order->items ?? [],
            'created_at' => $order->created_at?->toDateTimeString(),
        ]];
    }

    protected static function flagUnanswered(array $args, Conversation $conversation, bool $test): array
    {
        $question = trim((string) ($args['question'] ?? ''));
        if ($question === '') {
            return ['error' => 'No question provided.'];
        }

        if (!$test && $conversation->exists) {
            $workspaceId = $conversation->page?->workspace_id;
            if ($workspaceId) {
                UnansweredQuestion::create([
                    'workspace_id' => $workspaceId,
                    'conversation_id' => $conversation->id,
                    'question' => mb_substr($question, 0, 2000),
                ]);
            }
        }

        Log::info('thunderbot.unanswered', [
            'conversation_id' => $conversation->id ?? 'playground',
            'question' => mb_substr($question, 0, 200),
        ]);

        return [
            'ok' => true,
            'message' => 'Question flagged for the store team. Tell the customer someone will follow up with an answer.',
        ];
    }

    protected static function handoffToHuman(array $args, Conversation $conversation, bool $test): array
    {
        $reason = (string) ($args['reason'] ?? 'customer requested a human agent');

        if (!$test && $conversation->exists) {
            $recent = $conversation->messages()->latest()->limit(6)->get()->reverse()
                ->map(fn ($m) => ($m->direction === 'in' ? 'Customer' : 'Bot').': '.mb_substr((string) $m->body, 0, 300))
                ->implode("\n");

            $conversation->update([
                'status' => 'human',
                'handoff_notes' => "Reason: {$reason}\nAt: ".now()->toDateTimeString()."\n--- recent messages ---\n{$recent}",
            ]);

            // Hand the thread to the Page inbox so the agent sees it
            // there too. Best effort: the local status already flipped.
            try {
                $passResult = $conversation->page->messengerClient()
                    ->setConversation($conversation)
                    ->passThreadControl($conversation->psid, $reason);
                if (!empty($passResult['error'])) {
                    Log::info('thunderbot.handoff.pass_skipped', [
                        'conversation_id' => $conversation->id,
                        'error' => $passResult['error'],
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('thunderbot.handoff.pass_failed', [
                    'conversation_id' => $conversation->id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Store-team notifications (email + Telegram) — best effort,
            // never fatal to the handoff.
            self::notifyHandoffTeam($conversation, $reason);
        }

        Log::info('thunderbot.handoff', [
            'conversation_id' => $conversation->id ?? 'playground',
            'reason' => $reason,
        ]);

        return [
            'ok' => true,
            'status' => 'human',
            'message' => 'Conversation handed to a human agent. Tell the customer someone from the team will reply shortly.',
        ];
    }

    /**
     * Notify the store team about a handoff (email + Telegram), honoring
     * the workspace's handoff_notify_email / handoff_notify_telegram
     * settings. Best effort — never throws.
     */
    protected static function notifyHandoffTeam(Conversation $conversation, string $reason): void
    {
        try {
            $conversation->loadMissing('page.workspace');
            $workspace = $conversation->page?->workspace;
            if (!$workspace) {
                return;
            }

            if ($workspace->setting('handoff_notify_email', true)) {
                $email = $workspace->setting('handoff_notification_email');
                if (is_string($email) && trim($email) !== '') {
                    try {
                        Mail::to(trim($email))->send(
                            new HandoffRequestedMail($conversation->fresh()->load('page'), $workspace, $reason)
                        );
                    } catch (\Throwable $e) {
                        Log::warning('thunderbot.handoff.email_failed', [
                            'conversation_id' => $conversation->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            if ($workspace->setting('handoff_notify_telegram', true)) {
                try {
                    TelegramNotifier::notifyHandoff($workspace, $conversation, $reason);
                } catch (\Throwable $e) {
                    Log::warning('thunderbot.handoff.telegram_failed', [
                        'conversation_id' => $conversation->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('thunderbot.handoff.notify_failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}