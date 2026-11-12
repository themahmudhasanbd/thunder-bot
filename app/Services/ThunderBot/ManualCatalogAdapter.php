<?php

namespace App\Services\ThunderBot;

use App\Mail\OrderPlacedMail;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\ProductSource;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Adapter for a manually managed catalog stored in the product source's
 * `config` JSON column — the zero-integration option for new SaaS clients
 * (dashboard-managed):
 *
 *   config: {
 *     "catalog": [
 *       {"id": "p1", "name": "...", "price": 1500, "original_price": 2000,
 *        "currency": "৳", "description": "...", "category": "...",
 *        "brand": "...", "image_url": "https://...", "stock": 10}
 *     ]
 *   }
 *
 * Orders are real: createOrder persists an orders row (TB-####) linked to
 * the workspace/conversation; trackOrder reads the same table.
 */
class ManualCatalogAdapter implements ProductSourceAdapter
{
    protected ?Conversation $conversation = null;

    public function __construct(protected ?ProductSource $source = null) {}

    public function setConversation(?Conversation $conversation): void
    {
        $this->conversation = $conversation;
    }

    /** @return array<int, array> */
    protected function catalog(): array
    {
        $catalog = $this->source?->config['catalog'] ?? [];

        return is_array($catalog) ? array_values($catalog) : [];
    }

    protected function workspaceId(): ?string
    {
        return $this->conversation?->page?->workspace_id
            ?? $this->source?->workspace_id;
    }

    public function searchProducts(string $query, int $limit = 5): array
    {
        $query = mb_strtolower(trim($query));
        $limit = min(max($limit, 1), 10);
        $terms = preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $scored = [];
        foreach ($this->catalog() as $p) {
            $haystack = mb_strtolower(implode(' ', [
                $p['name'] ?? '', $p['category'] ?? '', $p['brand'] ?? '',
            ]));
            $score = 0;
            foreach ($terms as $t) {
                if (mb_strpos($haystack, $t) !== false) {
                    $score += mb_strlen($t) >= 4 ? 2 : 1;
                }
            }
            if ($score > 0 || $query === '') {
                $scored[] = ['score' => $score, 'product' => $p];
            }
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        $matches = array_slice(
            array_map(fn ($s) => $this->toNeutralProduct($s['product']), $scored),
            0,
            $limit
        );

        return ['query' => $query, 'count' => count($matches), 'products' => $matches];
    }

    public function getProduct(string $id): ?array
    {
        foreach ($this->catalog() as $p) {
            if ((string) ($p['id'] ?? '') === $id) {
                return $this->toNeutralProduct($p);
            }
        }

        return null;
    }

    public function getCategories(): array
    {
        $names = [];
        foreach ($this->catalog() as $p) {
            if (!empty($p['category'])) {
                $names[] = $p['category'];
            }
        }

        return array_values(array_unique($names));
    }

    public function createOrder(array $payload, bool $dryRun = false): array
    {
        $items = $payload['items'] ?? [];
        $customer = $payload['customer'] ?? [];

        if (!is_array($items) || $items === []) {
            return ['error' => 'No items in the order. Add at least one product first.'];
        }

        $orderFields = $this->source?->config['order_fields'] ?? [];
        $required = [];
        foreach (['name', 'phone', 'address'] as $field) {
            if (($orderFields[$field] ?? 'required') === 'required') {
                $required[] = $field;
            }
        }

        foreach (['name' => 'customer_name', 'phone' => 'customer_phone', 'address' => 'customer_address'] as $key => $label) {
            if (!in_array($key, $required, true)) {
                continue;
            }
            if (trim((string) ($customer[$key] ?? '')) === '') {
                return ['error' => "Missing required field: {$label}. Ask the customer for it first."];
            }
        }

        $lines = [];
        $total = 0.0;
        $currency = '৳';
        foreach ($items as $item) {
            $product = $this->getProduct((string) ($item['product_id'] ?? ''));
            if (!$product) {
                return ['error' => 'Product not found: '.($item['product_id'] ?? '?')];
            }
            $price = (float) ($product['price'] ?? 0);
            if ($price <= 0) {
                return ['error' => "Product '{$product['name']}' has no valid price; cannot order it."];
            }
            $qty = max((int) ($item['qty'] ?? 1), 1);
            $lines[] = [
                'product_id' => $product['id'],
                'name' => $product['name'],
                'price' => $price,
                'qty' => $qty,
                'line_total' => round($price * $qty, 2),
            ];
            $total += $price * $qty;
            $currency = $product['currency'] ?? $currency;
        }

        $orderNumber = Order::nextOrderNumber();

        $workspaceId = $this->workspaceId();
        $couponCode = trim((string) ($payload['coupon_code'] ?? ''));
        $discountAmount = 0.0;
        $coupon = null;
        if ($couponCode !== '') {
            if (!$workspaceId) {
                return ['error' => 'No workspace context for this order.'];
            }
            $coupon = CouponService::findByCode($workspaceId, $couponCode);
            if (!$coupon) {
                return ['error' => "Coupon '{$couponCode}' not found. Check the code and try again."];
            }
            $check = $coupon->validateForOrder(round($total, 2), trim((string) ($customer['phone'] ?? '')));
            if (!$check['ok']) {
                return ['error' => "Coupon '{$coupon->code}' is not valid: {$check['reason']}"];
            }
            $discountAmount = (float) $check['discount'];
        }

        if ($dryRun) {
            return [
                'ok' => true,
                'dry_run' => true,
                'order_number' => $orderNumber,
                'coupon_code' => $coupon?->code,
                'discount_amount' => $discountAmount,
                'total_amount' => round($total - $discountAmount, 2),
                'currency' => $currency,
                'status' => 'pending',
                'items' => $lines,
                'customer' => [
                    'name' => trim((string) ($customer['name'] ?? '')),
                    'phone' => trim((string) ($customer['phone'] ?? '')),
                    'address' => trim((string) ($customer['address'] ?? '')),
                ],
            ];
        }

        if (!$workspaceId) {
            return ['error' => 'No workspace context for this order.'];
        }

        $order = Order::create([
            'workspace_id' => $workspaceId,
            'conversation_id' => $this->conversation?->id,
            'order_number' => $orderNumber,
            'customer_name' => trim((string) ($customer['name'] ?? '')),
            'customer_phone' => trim((string) ($customer['phone'] ?? '')),
            'customer_address' => trim((string) ($customer['address'] ?? '')),
            'items' => $lines,
            'total' => round($total - $discountAmount, 2),
            'coupon_code' => $coupon?->code,
            'discount_amount' => $discountAmount,
            'currency' => $currency,
            'status' => 'pending',
            'source' => 'chat',
        ]);

        if ($coupon) {
            CouponService::recordRedemption($coupon, $order, $discountAmount);
        }

        $this->notifyClient($order);

        return [
            'ok' => true,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'total_amount' => (float) $order->total,
            'currency' => $order->currency,
            'status' => $order->status,
            'items' => $lines,
        ];
    }

    public function trackOrder(string $id): ?array
    {
        $workspaceId = $this->workspaceId();
        if (!$workspaceId || trim($id) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $id);

        $order = Order::where('workspace_id', $workspaceId)
            ->whereRaw('UPPER(order_number) = ?', [mb_strtoupper(trim($id))])
            ->latest('created_at')
            ->first();

        if (!$order && $digits !== '') {
            $candidates = Order::where('workspace_id', $workspaceId)->latest('created_at')->limit(200)->get();
            $order = $candidates->first(
                fn ($o) => preg_replace('/\D+/', '', (string) $o->customer_phone) === $digits
            );
        }

        if (!$order) {
            return null;
        }

        return [
            'order_number' => $order->order_number,
            'status' => $order->status,
            'total_amount' => (float) $order->total,
            'currency' => $order->currency,
            'customer_name' => $order->customer_name,
            'items' => $order->items ?? [],
            'created_at' => $order->created_at?->toDateTimeString(),
        ];
    }

    /**
     * Email the store owner about a new chat order — best effort,
     * must never break the order flow.
     */
    protected function notifyClient(Order $order): void
    {
        try {
            $workspace = $order->workspace;
            $email = $workspace?->setting('handoff_notification_email');
            if ($email) {
                Mail::to($email)->send(new OrderPlacedMail($order, $workspace));
            }
        } catch (\Throwable $e) {
            Log::warning('thunderbot.order.notify_failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }

        // Telegram order alert — best effort, never throws.
        try {
            $workspace = $order->workspace;
            if ($workspace) {
                TelegramNotifier::notifyOrder($workspace, $order);
            }
        } catch (\Throwable $e) {
            Log::warning('thunderbot.order.telegram_failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function toNeutralProduct(array $p): array
    {
        return [
            'id' => $p['id'] ?? null,
            'name' => $p['name'] ?? null,
            'price' => $p['price'] ?? null,
            'original_price' => $p['original_price'] ?? null,
            'currency' => $p['currency'] ?? '৳',
            'description' => isset($p['description']) ? mb_substr((string) $p['description'], 0, 500) : null,
            'category' => $p['category'] ?? null,
            'brand' => $p['brand'] ?? null,
            'image_url' => $p['image_url'] ?? null,
            'images' => array_values(array_filter((array) ($p['images'] ?? []))),
            'url' => $p['url'] ?? null,
            'stock' => $p['stock'] ?? null,
        ];
    }
}