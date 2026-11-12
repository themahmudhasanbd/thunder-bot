<?php

namespace App\Services\ThunderBot;

use App\Jobs\ProcessBroadcast;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\Conversation;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Page;
use App\Models\ProductSource;
use App\Models\UnansweredQuestion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * MCP tool registry (Phase 1 read-only + Phase 2 write tools). Tools are
 * thin adapters over the existing services and PortalQueryService — no
 * business logic lives here.
 *
 * Every tool derives workspace_id from the caller's Bearer token; tool
 * arguments never carry a workspace identifier. Write tools (flagged
 * 'write' => true in their definition) additionally require the mcp:write
 * token ability, enforced in call().
 */
class McpToolRegistry
{
    public const ABILITY_READ = 'mcp:read';
    public const ABILITY_WRITE = 'mcp:write';

    /**
     * Tool definitions in MCP tools/list shape. Each entry also carries
     * Laravel validation `rules` used to validate tools/call arguments.
     */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'search_products',
                'description' => 'Full-text search over the workspace product catalog. Returns matching products with id, name, price, category and stock.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Search text, e.g. a product name or category'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10, 'default' => 10, 'description' => 'Max results (default 10)'],
                    ],
                    'required' => ['query'],
                ],
                'rules' => ['query' => ['required', 'string', 'max:200'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:10']],
            ],
            [
                'name' => 'get_product',
                'description' => "One product's detail: price, original price, stock, category, brand, description and images.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => 'string', 'description' => 'The product id from search_products'],
                    ],
                    'required' => ['product_id'],
                ],
                'rules' => ['product_id' => ['required', 'string', 'max:100']],
            ],
            [
                'name' => 'list_orders',
                'description' => 'Paginated orders, newest first. Filter by status or free-text search (order number, customer name, phone).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'description' => 'Order status filter, e.g. pending, confirmed, delivered, cancelled'],
                        'search' => ['type' => 'string', 'description' => 'Matches order number, customer name or phone'],
                        'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                    ],
                ],
                'rules' => [
                    'status' => ['sometimes', 'string', 'max:50'],
                    'search' => ['sometimes', 'string', 'max:200'],
                    'page' => ['sometimes', 'integer', 'min:1'],
                    'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
                ],
            ],
            [
                'name' => 'get_order',
                'description' => 'One order with items, customer details, totals and courier tracking fields.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => ['type' => 'string', 'description' => 'The order id from list_orders'],
                    ],
                    'required' => ['order_id'],
                ],
                'rules' => ['order_id' => ['required', 'string', 'max:100']],
            ],
            [
                'name' => 'sales_analytics',
                'description' => 'Revenue and conversion funnel for the last N days: totals, orders per day, funnel, attribution.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'range_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 90, 'default' => 30, 'description' => 'Lookback window in days'],
                    ],
                ],
                'rules' => ['range_days' => ['sometimes', 'integer', 'min:1', 'max:90']],
            ],
            [
                'name' => 'list_conversations',
                'description' => 'Paginated customer conversations, newest first. Filter by channel, open/closed status, or search message text / PSID.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'search' => ['type' => 'string', 'description' => 'Matches PSID or any message text'],
                        'status' => ['type' => 'string', 'enum' => ['open', 'closed'], 'description' => 'open = bot handling, closed = handed to a human'],
                        'channel' => ['type' => 'string', 'enum' => ['messenger', 'instagram']],
                        'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                    ],
                ],
                'rules' => [
                    'search' => ['sometimes', 'string', 'max:200'],
                    'status' => ['sometimes', 'in:open,closed'],
                    'channel' => ['sometimes', 'in:messenger,instagram'],
                    'page' => ['sometimes', 'integer', 'min:1'],
                    'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
                ],
            ],
            [
                'name' => 'get_conversation',
                'description' => 'Full conversation thread with every message (bot, customer, human agent).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'conversation_id' => ['type' => 'string', 'description' => 'The conversation id from list_conversations'],
                    ],
                    'required' => ['conversation_id'],
                ],
                'rules' => ['conversation_id' => ['required', 'string', 'max:100']],
            ],
            [
                'name' => 'billing_status',
                'description' => 'Current plan, subscription state, usage meters (with 80%/100% warning flags) and overdue invoices. Answers "am I about to hit my limits?".',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
                'rules' => [],
            ],
            [
                'name' => 'list_invoices',
                'description' => 'Invoices newest first: number, plan, period, amount, status, due/paid dates.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                    ],
                ],
                'rules' => [
                    'page' => ['sometimes', 'integer', 'min:1'],
                    'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
                ],
            ],
            [
                'name' => 'list_coupons',
                'description' => 'Coupons with codes, discount values and usage counts.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'active_only' => ['type' => 'boolean', 'default' => true, 'description' => 'Only active coupons'],
                        'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50],
                    ],
                ],
                'rules' => [
                    'active_only' => ['sometimes', 'boolean'],
                    'page' => ['sometimes', 'integer', 'min:1'],
                    'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
                ],
            ],
            [
                'name' => 'thunderbot_help',
                'description' => 'What this MCP server can do: capability summary and docs URL. Takes no arguments.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
                'rules' => [],
            ],
            [
                'name' => 'create_coupon',
                'description' => 'Create a discount coupon for your store. Code is auto-uppercased and must be unique per workspace. Percent values may not exceed 100.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'code' => ['type' => 'string', 'description' => 'Coupon code, e.g. EID20 (auto-uppercased)'],
                        'type' => ['type' => 'string', 'enum' => ['percent', 'fixed'], 'description' => 'percent = % off, fixed = flat amount off'],
                        'value' => ['type' => 'number', 'description' => 'Discount value (percent: 1-100, fixed: currency amount)'],
                        'min_order_amount' => ['type' => 'number', 'description' => 'Minimum order subtotal'],
                        'max_uses' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Total redemption cap'],
                        'per_customer_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                        'starts_at' => ['type' => 'string', 'description' => 'ISO datetime when the coupon becomes valid'],
                        'ends_at' => ['type' => 'string', 'description' => 'ISO datetime when the coupon expires'],
                        'is_active' => ['type' => 'boolean', 'default' => true],
                    ],
                    'required' => ['code', 'type', 'value'],
                ],
                'rules' => [
                    'code' => ['required', 'string', 'max:64'],
                    'type' => ['required', 'string', 'in:percent,fixed'],
                    'value' => ['required', 'numeric', 'min:0.01'],
                    'min_order_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                    'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
                    'per_customer_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
                    'starts_at' => ['sometimes', 'nullable', 'date'],
                    'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
                    'is_active' => ['sometimes', 'boolean'],
                ],
                'write' => true,
            ],
            [
                'name' => 'update_coupon',
                'description' => 'Update a coupon: toggle active, change dates, caps or value. Code stays unique per workspace.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'coupon_id' => ['type' => 'string', 'description' => 'The coupon id from list_coupons'],
                        'code' => ['type' => 'string'],
                        'type' => ['type' => 'string', 'enum' => ['percent', 'fixed']],
                        'value' => ['type' => 'number'],
                        'min_order_amount' => ['type' => 'number'],
                        'max_uses' => ['type' => 'integer', 'minimum' => 1],
                        'per_customer_limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                        'starts_at' => ['type' => 'string'],
                        'ends_at' => ['type' => 'string'],
                        'is_active' => ['type' => 'boolean'],
                    ],
                    'required' => ['coupon_id'],
                ],
                'rules' => [
                    'coupon_id' => ['required', 'string', 'max:100'],
                    'code' => ['sometimes', 'string', 'max:64'],
                    'type' => ['sometimes', 'string', 'in:percent,fixed'],
                    'value' => ['sometimes', 'numeric', 'min:0.01'],
                    'min_order_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                    'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
                    'per_customer_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
                    'starts_at' => ['sometimes', 'nullable', 'date'],
                    'ends_at' => ['sometimes', 'nullable', 'date'],
                    'is_active' => ['sometimes', 'boolean'],
                ],
                'write' => true,
            ],
            [
                'name' => 'create_broadcast',
                'description' => 'Create a SCHEDULED broadcast to a customer segment — it NEVER sends immediately. Double-confirm with the merchant before calling: this messages real customers. Returns reachable_count preview. scheduled_at is required and must be in the future (set it ~5 minutes out to send soon). Honors the per-page daily cap.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Internal label, e.g. "Eid sale reminder"'],
                        'page_id' => ['type' => 'string', 'description' => 'The Page id the broadcast goes out from'],
                        'segment' => ['type' => 'string', 'enum' => ['all', 'engaged_7d', 'ordered', 'no_order']],
                        'message' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Message text (max 2000 chars)'],
                        'scheduled_at' => ['type' => 'string', 'description' => 'ISO datetime in the future when it sends'],
                    ],
                    'required' => ['name', 'page_id', 'segment', 'message', 'scheduled_at'],
                ],
                'rules' => [
                    'name' => ['required', 'string', 'max:255'],
                    'page_id' => ['required', 'string', 'max:100'],
                    'segment' => ['required', 'string', 'in:all,engaged_7d,ordered,no_order'],
                    'message' => ['required', 'string', 'max:2000'],
                    'scheduled_at' => ['required', 'date', 'after:now'],
                ],
                'write' => true,
            ],
            [
                'name' => 'update_product',
                'description' => 'Partially update one catalog product (price, stock, name, category). Only the fields you pass change; everything else is preserved.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => 'string', 'description' => 'The product id from search_products'],
                        'name' => ['type' => 'string', 'maxLength' => 255],
                        'price' => ['type' => 'number', 'minimum' => 0],
                        'original_price' => ['type' => 'number', 'minimum' => 0],
                        'stock' => ['type' => 'integer', 'minimum' => 0],
                        'category' => ['type' => 'string', 'maxLength' => 100],
                    ],
                    'required' => ['product_id'],
                ],
                'rules' => [
                    'product_id' => ['required', 'string', 'max:100'],
                    'name' => ['sometimes', 'string', 'max:255'],
                    'price' => ['sometimes', 'numeric', 'min:0'],
                    'original_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
                    'stock' => ['sometimes', 'integer', 'min:0'],
                    'category' => ['sometimes', 'string', 'max:100'],
                ],
                'write' => true,
            ],
            [
                'name' => 'reply_to_conversation',
                'description' => 'Send a human reply into a customer conversation via Messenger. Respects opt-out and Meta\'s 24-hour messaging window — if the window expired the message is NOT sent and you get suppressed:outside_24h_window instead of silent failure.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'conversation_id' => ['type' => 'string', 'description' => 'The conversation id from list_conversations'],
                        'message' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Reply text (max 2000 chars)'],
                    ],
                    'required' => ['conversation_id', 'message'],
                ],
                'rules' => [
                    'conversation_id' => ['required', 'string', 'max:100'],
                    'message' => ['required', 'string', 'max:2000'],
                ],
                'write' => true,
            ],
            [
                'name' => 'resolve_handoff',
                'description' => 'Hand a human-owned conversation back to the AI bot (status human → bot).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'conversation_id' => ['type' => 'string', 'description' => 'A conversation currently with status human'],
                    ],
                    'required' => ['conversation_id'],
                ],
                'rules' => ['conversation_id' => ['required', 'string', 'max:100']],
                'write' => true,
            ],
            [
                'name' => 'update_order_status',
                'description' => 'Move an order through its lifecycle: pending → confirmed → preparing → shipped → delivered, or cancelled.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => ['type' => 'string', 'description' => 'The order id from list_orders'],
                        'status' => ['type' => 'string', 'enum' => ['pending', 'confirmed', 'preparing', 'shipped', 'delivered', 'cancelled']],
                    ],
                    'required' => ['order_id', 'status'],
                ],
                'rules' => [
                    'order_id' => ['required', 'string', 'max:100'],
                    'status' => ['required', 'string', 'in:pending,confirmed,preparing,shipped,delivered,cancelled'],
                ],
                'write' => true,
            ],
            [
                'name' => 'promote_faq',
                'description' => 'Promote an unanswered customer question into the product-source knowledge base with your answer, and mark it resolved.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'unanswered_id' => ['type' => 'string', 'description' => 'The unanswered question id'],
                        'answer' => ['type' => 'string', 'maxLength' => 5000, 'description' => 'The canonical answer to store'],
                    ],
                    'required' => ['unanswered_id', 'answer'],
                ],
                'rules' => [
                    'unanswered_id' => ['required', 'string', 'max:100'],
                    'answer' => ['required', 'string', 'max:5000'],
                ],
                'write' => true,
            ],
        ];
    }

    /**
     * Dispatch a tools/call. Returns the MCP result object
     * ({content, structuredContent}). Throws McpToolException on errors.
     */
    public static function call(string $tool, array $args, User $user): array
    {
        $def = collect(self::definitions())->firstWhere('name', $tool);

        if (!$def) {
            throw new McpToolException(-32601, "Unknown tool: {$tool}.", 404, ['tool' => $tool]);
        }

        if (!empty($def['write']) && !$user->tokenCan(self::ABILITY_WRITE)) {
            throw new McpToolException(
                -32003,
                'This tool requires a personal API token with the mcp:write ability.',
                403,
                ['code' => 'mcp_write_required', 'tool' => $tool]
            );
        }

        $validator = Validator::make($args, $def['rules'] ?? []);
        if ($validator->fails()) {
            throw new McpToolException(
                -32602,
                'Invalid tool arguments: '.$validator->errors()->first(),
                422,
                ['errors' => $validator->errors()->toArray()]
            );
        }

        $data = $validator->validated();
        $workspaceId = $user->workspace_id;

        $structured = match ($tool) {
            'search_products' => self::searchProducts($data, $user),
            'get_product' => self::getProduct($data, $user),
            'list_orders' => self::listOrders($data, $workspaceId),
            'get_order' => self::getOrder($data, $workspaceId),
            'sales_analytics' => self::salesAnalytics($data, $workspaceId),
            'list_conversations' => self::listConversations($data, $workspaceId),
            'get_conversation' => self::getConversation($data, $workspaceId),
            'billing_status' => self::billingStatus($user),
            'list_invoices' => self::listInvoices($data, $workspaceId),
            'list_coupons' => self::listCoupons($data, $workspaceId),
            'thunderbot_help' => self::help($user),
            'create_coupon' => self::createCoupon($data, $user),
            'update_coupon' => self::updateCoupon($data, $user),
            'create_broadcast' => self::createBroadcast($data, $user),
            'update_product' => self::updateProduct($data, $user),
            'reply_to_conversation' => self::replyToConversation($data, $user),
            'resolve_handoff' => self::resolveHandoff($data, $user),
            'update_order_status' => self::updateOrderStatus($data, $user),
            'promote_faq' => self::promoteFaq($data, $user),
        };

        if ($user->workspace->setting('mcp_redact_pii', false)) {
            $structured = self::redactPii($structured);
        }

        return [
            'content' => [
                ['type' => 'text', 'text' => json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            ],
            'structuredContent' => $structured,
        ];
    }

    /**
     * Mask customer phone/address in tool outputs when the workspace
     * enabled the mcp_redact_pii setting. Phones keep their last 4
     * digits; addresses are fully redacted.
     */
    protected static function redactPii(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = is_array($v) ? self::redactPii($v) : self::redactPiiScalar($k, $v);
        }

        return $out;
    }

    protected static function redactPiiScalar(string|int $key, mixed $value): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        $k = strtolower((string) $key);
        if (in_array($k, ['customer_phone', 'phone', 'phone_number'], true)) {
            return str_repeat('*', max(0, strlen($value) - 4)).substr($value, -4);
        }
        if (in_array($k, ['customer_address', 'address', 'delivery_address', 'shipping_address'], true)) {
            return '[redacted]';
        }

        return $value;
    }

    // ------------------------------------------------------------------
    // Tool implementations — thin adapters, no business logic.
    // ------------------------------------------------------------------

    protected static function catalogAdapter(User $user): ?object
    {
        $source = $user->workspace->productSources()->orderBy('created_at')->first();
        if (!$source) {
            return null;
        }

        return ProductSourceRegistry::adapterFor($source);
    }

    protected static function searchProducts(array $args, User $user): array
    {
        $adapter = self::catalogAdapter($user);
        if (!$adapter) {
            return ['products' => [], 'count' => 0, 'note' => 'No product source connected to this workspace.'];
        }

        $search = $adapter->searchProducts($args['query'], (int) ($args['limit'] ?? 10));
        $products = array_values($search['products'] ?? []);

        return ['products' => $products, 'count' => $search['count'] ?? count($products)];
    }

    protected static function getProduct(array $args, User $user): array
    {
        $adapter = self::catalogAdapter($user);
        $product = $adapter?->getProduct($args['product_id']);

        if (!$product) {
            throw new McpToolException(-32004, 'Product not found.', 404, ['product_id' => $args['product_id']]);
        }

        return ['product' => $product];
    }

    protected static function listOrders(array $args, string $workspaceId): array
    {
        $paginator = PortalQueryService::orders($workspaceId, $args);

        return [
            'orders' => $paginator->getCollection()->map(fn ($o) => $o->toDashboardArray())->values()->all(),
            'meta' => self::meta($paginator),
        ];
    }

    protected static function getOrder(array $args, string $workspaceId): array
    {
        $order = PortalQueryService::order($workspaceId, $args['order_id']);

        if (!$order) {
            throw new McpToolException(-32004, 'Order not found.', 404, ['order_id' => $args['order_id']]);
        }

        return ['order' => $order->toDashboardArray()];
    }

    protected static function salesAnalytics(array $args, string $workspaceId): array
    {
        return ['analytics' => AnalyticsService::build($workspaceId, (int) ($args['range_days'] ?? 30))];
    }

    protected static function listConversations(array $args, string $workspaceId): array
    {
        $paginator = PortalQueryService::conversations($workspaceId, $args);

        $rows = $paginator->getCollection()
            ->map(fn ($c) => PortalQueryService::conversationListRow($c))
            ->values()->all();

        return ['conversations' => $rows, 'meta' => self::meta($paginator)];
    }

    protected static function getConversation(array $args, string $workspaceId): array
    {
        $c = PortalQueryService::conversation($workspaceId, $args['conversation_id']);

        if (!$c) {
            throw new McpToolException(-32004, 'Conversation not found.', 404, ['conversation_id' => $args['conversation_id']]);
        }

        return ['conversation' => PortalQueryService::conversationDetailRow($c)];
    }

    protected static function billingStatus(User $user): array
    {
        return PortalQueryService::billingSnapshot($user, app(PlanLimitService::class));
    }

    protected static function listInvoices(array $args, string $workspaceId): array
    {
        $paginator = PortalQueryService::invoices($workspaceId, $args);

        $rows = $paginator->getCollection()
            ->map(fn ($i) => PortalQueryService::invoiceRow($i))
            ->values()->all();

        return ['invoices' => $rows, 'meta' => self::meta($paginator)];
    }

    protected static function listCoupons(array $args, string $workspaceId): array
    {
        $paginator = PortalQueryService::coupons($workspaceId, (bool) ($args['active_only'] ?? true), $args);

        $rows = $paginator->getCollection()
            ->map(fn ($c) => PortalQueryService::couponRow($c))
            ->values()->all();

        return ['coupons' => $rows, 'meta' => self::meta($paginator)];
    }

    protected static function help(User $user): array
    {
        $canWrite = $user->tokenCan(self::ABILITY_WRITE);
        $names = array_column(self::definitions(), 'name');

        return [
            'server' => 'Thunder Bot MCP (Phase 2 — read + write)',
            'tools' => $names,
            'write_enabled' => $canWrite,
            'docs' => 'https://bot.thundernexus.com/docs/mcp',
            'summary' => $canWrite
                ? 'Operate your Thunder Bot store through AI: search the product catalog, list and inspect orders, read customer conversations, check sales analytics, billing status, invoices and coupons — plus write tools: create/update coupons, schedule broadcasts, update products and order statuses, reply to conversations, resolve handoffs and promote FAQs. All tools are scoped to your workspace.'
                : 'Operate your Thunder Bot store through AI: search the product catalog, list and inspect orders, read customer conversations, check sales analytics, billing status, invoices and coupons. All tools are read-only and scoped to your workspace. Write tools (coupons, broadcasts, products, orders, replies) need a token with the mcp:write ability.',
        ];
    }

    public static function isWriteTool(string $tool): bool
    {
        $def = collect(self::definitions())->firstWhere('name', $tool);

        return !empty($def['write']);
    }

    protected static function meta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    // ------------------------------------------------------------------
    // Phase 2 — write tools. Same validation rules and side effects as the
    // dashboard REST endpoints; the MCP tool and the dashboard button
    // cannot disagree.
    // ------------------------------------------------------------------

    protected static function assertSaneCouponValue(array $data, ?string $existingType = null): void
    {
        $type = $data['type'] ?? $existingType;
        if ($type === 'percent' && (float) ($data['value'] ?? 0) > 100) {
            throw new McpToolException(-32602, 'Percent value cannot exceed 100.', 422);
        }
    }

    protected static function createCoupon(array $data, User $user): array
    {
        $workspaceId = $user->workspace_id;
        $code = mb_strtoupper(trim((string) $data['code']));

        if (Coupon::where('workspace_id', $workspaceId)->where('code', $code)->exists()) {
            throw new McpToolException(-32602, "Coupon code '{$code}' already exists in this workspace.", 422, ['code' => 'duplicate_coupon_code']);
        }

        self::assertSaneCouponValue($data);

        // Skip null optionals so NOT NULL columns fall back to their DB
        // defaults (e.g. min_order_amount → 0) instead of violating constraints.
        $attrs = [
            'workspace_id' => $workspaceId,
            'code' => $code,
            'type' => $data['type'],
            'value' => $data['value'],
            'is_active' => $data['is_active'] ?? true,
        ];
        foreach (['min_order_amount', 'max_uses', 'per_customer_limit', 'starts_at', 'ends_at'] as $k) {
            if (($data[$k] ?? null) !== null) {
                $attrs[$k] = $data[$k];
            }
        }

        $coupon = Coupon::create($attrs);

        return ['coupon' => $coupon->toArray()];
    }

    protected static function updateCoupon(array $data, User $user): array
    {
        $workspaceId = $user->workspace_id;
        $coupon = Coupon::where('workspace_id', $workspaceId)->find($data['coupon_id']);

        if (!$coupon) {
            throw new McpToolException(-32004, 'Coupon not found.', 404, ['coupon_id' => $data['coupon_id']]);
        }

        $patch = [];
        if (array_key_exists('code', $data)) {
            $code = mb_strtoupper(trim((string) $data['code']));
            $dup = Coupon::where('workspace_id', $workspaceId)
                ->where('code', $code)
                ->where('id', '!=', $coupon->id)
                ->exists();
            if ($dup) {
                throw new McpToolException(-32602, "Coupon code '{$code}' already exists in this workspace.", 422, ['code' => 'duplicate_coupon_code']);
            }
            $patch['code'] = $code;
        }
        foreach (['type', 'value', 'min_order_amount', 'max_uses', 'per_customer_limit', 'starts_at', 'ends_at', 'is_active'] as $k) {
            if (array_key_exists($k, $data)) {
                $patch[$k] = $data[$k];
            }
        }

        self::assertSaneCouponValue($patch, $coupon->type);

        $starts = $patch['starts_at'] ?? $coupon->starts_at;
        $ends = $patch['ends_at'] ?? $coupon->ends_at;
        if ($starts && $ends && Carbon::parse($ends)->lt(Carbon::parse($starts))) {
            throw new McpToolException(-32602, 'ends_at must be after or equal to starts_at.', 422);
        }

        $coupon->update($patch);

        return ['coupon' => $coupon->fresh()->toArray()];
    }

    protected static function createBroadcast(array $data, User $user): array
    {
        $workspace = $user->workspace;
        $page = Page::where('workspace_id', $workspace->id)->find($data['page_id']);

        if (!$page) {
            throw new McpToolException(-32004, 'Page not found in this workspace.', 404, ['page_id' => $data['page_id']]);
        }
        if (!$page->bot_enabled) {
            throw new McpToolException(-32602, 'The bot is disabled on this Page.', 422, ['code' => 'bot_disabled']);
        }

        $probe = new Broadcast([
            'workspace_id' => $workspace->id,
            'page_id' => $page->id,
            'segment' => $data['segment'],
        ]);
        $reachable = $probe->recipientConversations()->count();

        $cap = max(10, min(100000, (int) $workspace->setting('broadcast_daily_cap', 1000)));
        $sentToday = BroadcastRecipient::where('status', 'sent')
            ->whereDate('sent_at', today())
            ->whereHas('broadcast', fn ($q) => $q->where('page_id', $page->id))
            ->count();
        if ($sentToday >= $cap) {
            throw new McpToolException(
                -32602,
                "Daily broadcast cap reached for this Page ({$sentToday} of {$cap} sent today).",
                422,
                ['code' => 'broadcast_cap_reached', 'sent_today' => $sentToday, 'daily_cap' => $cap]
            );
        }

        $scheduledAt = Carbon::parse($data['scheduled_at']);

        $broadcast = Broadcast::create([
            'workspace_id' => $workspace->id,
            'page_id' => $page->id,
            'name' => $data['name'],
            'message' => $data['message'],
            'segment' => $data['segment'],
            'status' => 'scheduled',
            'scheduled_at' => $scheduledAt,
        ]);

        ProcessBroadcast::dispatch($broadcast->id)->delay($scheduledAt);

        return [
            'broadcast' => [
                'id' => $broadcast->id,
                'name' => $broadcast->name,
                'status' => $broadcast->status,
                'scheduled_at' => $broadcast->scheduled_at?->toDateTimeString(),
                'segment' => $broadcast->segment,
            ],
            'reachable_count' => $reachable,
            'note' => 'Broadcast scheduled — it sends automatically at the scheduled time. Cancel it from the dashboard Broadcasts page if plans change.',
        ];
    }

    protected static function updateProduct(array $data, User $user): array
    {
        $source = $user->workspace->productSources()->orderBy('created_at')->first();

        if (!$source) {
            throw new McpToolException(-32004, 'No product source connected to this workspace.', 404);
        }

        $catalog = ($source->config ?? [])['catalog'] ?? [];
        $idx = null;
        foreach ($catalog as $i => $item) {
            if (is_array($item) && (string) ($item['id'] ?? '') === (string) $data['product_id']) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            throw new McpToolException(-32004, 'Product not found in this workspace catalog.', 404, ['product_id' => $data['product_id']]);
        }

        foreach (['name', 'price', 'original_price', 'stock', 'category'] as $k) {
            if (array_key_exists($k, $data)) {
                $catalog[$idx][$k] = $data[$k];
            }
        }

        // Same catalog validation the dashboard update path applies
        // (ValidationException bubbles to the controller → -32602/422).
        $validated = CatalogValidator::validateCatalog(array_values($catalog));

        $config = $source->config ?? [];
        $config['catalog'] = $validated;
        $source->update(['config' => $config]);

        return ['product' => $validated[$idx]];
    }

    protected static function replyToConversation(array $data, User $user): array
    {
        $conversation = Conversation::where('id', $data['conversation_id'])
            ->whereHas('page', fn ($q) => $q->where('workspace_id', $user->workspace_id))
            ->first();

        if (!$conversation) {
            throw new McpToolException(-32004, 'Conversation not found.', 404, ['conversation_id' => $data['conversation_id']]);
        }

        try {
            $result = $conversation->page->messengerClient()
                ->setConversation($conversation)
                ->sendText($conversation->psid, $data['message']);
        } catch (\Throwable $e) {
            Log::warning('mcp.reply_to_conversation.failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
            throw new McpToolException(-32603, 'Send failed: '.$e->getMessage(), 502);
        }

        if (($result['suppressed'] ?? false) === true) {
            return [
                'sent' => false,
                'suppressed' => $result['reason'] ?? 'unknown',
                'note' => 'The message was NOT sent — the customer opted out or is outside Meta\'s 24-hour messaging window.',
            ];
        }

        $message = $conversation->messages()->create([
            'direction' => 'out',
            'sender' => 'page',
            'body' => $data['message'],
            'payload' => ['via' => 'send_api', 'kind' => 'manual_reply', 'source' => 'mcp'],
        ]);
        $conversation->update(['last_message_at' => now()]);

        return [
            'sent' => true,
            'message' => [
                'id' => $message->id,
                'body' => $message->body,
                'created_at' => $message->created_at?->toDateTimeString(),
            ],
        ];
    }

    protected static function resolveHandoff(array $data, User $user): array
    {
        $workspaceId = $user->workspace_id;

        $resolved = Conversation::where('id', $data['conversation_id'])
            ->where('status', 'human')
            ->whereHas('page', fn ($q) => $q->where('workspace_id', $workspaceId))
            ->update(['status' => 'bot']);

        if ($resolved) {
            return ['resolved' => true, 'conversation_id' => $data['conversation_id'], 'status' => 'bot'];
        }

        $exists = Conversation::where('id', $data['conversation_id'])
            ->whereHas('page', fn ($q) => $q->where('workspace_id', $workspaceId))
            ->exists();

        if (!$exists) {
            throw new McpToolException(-32004, 'Conversation not found.', 404, ['conversation_id' => $data['conversation_id']]);
        }

        return [
            'resolved' => false,
            'conversation_id' => $data['conversation_id'],
            'note' => 'Conversation is not currently handed to a human (status is not human) — nothing to resolve.',
        ];
    }

    protected static function updateOrderStatus(array $data, User $user): array
    {
        $order = Order::where('workspace_id', $user->workspace_id)->find($data['order_id']);

        if (!$order) {
            throw new McpToolException(-32004, 'Order not found.', 404, ['order_id' => $data['order_id']]);
        }

        $order->update(['status' => $data['status']]);

        return ['order' => $order->fresh()->toDashboardArray()];
    }

    protected static function promoteFaq(array $data, User $user): array
    {
        $workspaceId = $user->workspace_id;
        $unanswered = UnansweredQuestion::where('workspace_id', $workspaceId)->find($data['unanswered_id']);

        if (!$unanswered) {
            throw new McpToolException(-32004, 'Unanswered question not found.', 404, ['unanswered_id' => $data['unanswered_id']]);
        }

        $source = ProductSource::where('workspace_id', $workspaceId)->first();
        if (!$source) {
            throw new McpToolException(
                -32602,
                'No product source configured for this workspace yet — add one before promoting FAQs.',
                422,
                ['code' => 'no_product_source']
            );
        }

        $kb = $source->knowledge_base ?? [];
        $kb[] = ['question' => $unanswered->question, 'answer' => $data['answer']];
        $source->update(['knowledge_base' => CatalogValidator::normalizeKnowledgeBase($kb)]);
        $unanswered->update(['resolved_at' => now()]);

        return [
            'ok' => true,
            'faq' => ['question' => $unanswered->question, 'answer' => $data['answer']],
        ];
    }
}
