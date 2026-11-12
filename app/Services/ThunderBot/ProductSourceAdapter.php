<?php

namespace App\Services\ThunderBot;

use App\Models\Conversation;

/**
 * Generic product/order source adapter.
 *
 * Each client workspace connects one or more product sources; the concrete
 * backend (a Laravel API, Shopify, WooCommerce, manual catalog, ...) hides
 * behind this interface. Every returned shape is neutral — no
 * client-specific naming may leak into the generic pipeline.
 *
 * Neutral product shape:
 *   id, name, price, original_price, currency, description,
 *   category, brand, image_url, images[], url, stock
 *
 * Neutral order shape (createOrder):
 *   ok, order_id, order_number, total_amount, currency, status
 *   — or ['error' => message] on failure.
 *
 * Neutral tracked-order shape (trackOrder), null when not found:
 *   order_number, status, total_amount, currency, customer_name, created_at
 */
interface ProductSourceAdapter
{
    /**
     * Search the catalog. Returns
     * ['query' => string, 'count' => int, 'products' => neutral product[]].
     */
    public function searchProducts(string $query, int $limit = 5): array;

    /** Full detail for one neutral product, or null when not found. */
    public function getProduct(string $id): ?array;

    /** List of category names. */
    public function getCategories(): array;

    /**
     * Create a cash-on-delivery order.
     * $payload: items [{product_id, qty}], customer {name, phone, address}.
     * $dryRun: validate + preview without persisting (playground).
     * Returns the neutral order shape, or ['error' => message].
     */
    public function createOrder(array $payload, bool $dryRun = false): array;

    /** Look up an order by order number (or phone). Null when not found. */
    public function trackOrder(string $id): ?array;

    /**
     * Bind the active chat conversation so orders link to the right
     * workspace/conversation. Called by the pipeline before tool use.
     */
    public function setConversation(?Conversation $conversation): void;
}