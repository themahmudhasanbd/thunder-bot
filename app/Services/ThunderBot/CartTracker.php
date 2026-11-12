<?php

namespace App\Services\ThunderBot;

use App\Jobs\CheckCartAbandonment;
use App\Models\CartSession;
use App\Models\Conversation;
use App\Models\Workspace;

/**
 * Tracks chat "carts": product interest + partial customer info per
 * conversation. A session with items but no order goes abandoned after the
 * workspace's cart_idle_minutes (default 60); the delayed
 * CheckCartAbandonment chain then reminds the customer (up to
 * cart_max_reminders, default 2; Meta 24h window enforced at send time).
 */
class CartTracker
{
    // Defaults for the workspace settings below (kept as constants so the
    // documented defaults stay visible; all live reads go through the
    // setting() helpers).
    public const ABANDON_AFTER_MINUTES = 60;
    public const MAX_REMINDERS = 2;
    public const SECOND_REMINDER_DELAY_HOURS = 20;

    /** Idle minutes before a session counts as abandoned. */
    public static function abandonAfterMinutes(?Workspace $workspace): int
    {
        $v = (int) ($workspace?->setting('cart_idle_minutes', self::ABANDON_AFTER_MINUTES)
            ?? self::ABANDON_AFTER_MINUTES);

        return max(5, min(1440, $v));
    }

    /** Max recovery reminders per abandoned session. */
    public static function maxReminders(?Workspace $workspace): int
    {
        $v = (int) ($workspace?->setting('cart_max_reminders', self::MAX_REMINDERS)
            ?? self::MAX_REMINDERS);

        return max(0, min(5, $v));
    }

    /** Hours after abandonment before the second reminder check. */
    public static function secondReminderDelayHours(?Workspace $workspace): int
    {
        $v = (int) ($workspace?->setting('cart_reminder_delay_hours', self::SECOND_REMINDER_DELAY_HOURS)
            ?? self::SECOND_REMINDER_DELAY_HOURS);

        return max(1, min(72, $v));
    }

    /** Customer viewed a product in detail — strongest cart signal. */
    public static function touchProduct(Conversation $conversation, array $product): void
    {
        $session = self::session($conversation);
        $wasAbandoned = $session->status === 'abandoned';

        $items = $session->items ?? [];
        $productId = $product['id'] ?? null;
        $items = array_values(array_filter(
            $items,
            fn ($i) => ($i['id'] ?? null) !== $productId
        ));
        array_unshift($items, [
            'id' => $productId,
            'name' => $product['name'] ?? 'Product',
            'price' => $product['price'] ?? null,
        ]);
        $items = array_slice($items, 0, 10);

        $session->update([
            'items' => $items,
            'status' => 'active',
            'last_activity_at' => now(),
            'abandoned_at' => $wasAbandoned ? null : $session->abandoned_at,
            'reminders_sent' => $wasAbandoned ? 0 : (int) ($session->reminders_sent ?? 0),
        ]);

        // Every touch schedules its own check (workspace idle minutes out);
        // the check is idempotent, so overlapping schedules are harmless.
        // No self-perpetuating chain (sync queue drivers ignore delays).
        self::scheduleCheck($session->id, self::workspaceFor($conversation));
    }

    /** Partial customer info (e.g. from a failed/partial order attempt). */
    public static function recordCustomer(Conversation $conversation, array $customer): void
    {
        $session = self::session($conversation);

        $session->update([
            'customer_name' => $customer['name'] !== '' ? $customer['name'] : $session->customer_name,
            'customer_phone' => $customer['phone'] !== '' ? $customer['phone'] : $session->customer_phone,
            'last_activity_at' => now(),
        ]);

        self::scheduleCheck($session->id, self::workspaceFor($conversation));
    }

    /** An order completed — close the session as ordered/recovered. */
    public static function markOrdered(Conversation $conversation): void
    {
        $session = CartSession::where('conversation_id', $conversation->id)
            ->whereIn('status', ['active', 'abandoned'])
            ->first();

        if ($session) {
            $session->update([
                'status' => $session->status === 'abandoned' ? 'recovered' : 'ordered',
                'recovered_at' => now(),
            ]);
        }
    }

    public static function scheduleCheck(string $sessionId, ?Workspace $workspace = null): void
    {
        CheckCartAbandonment::dispatch($sessionId)
            ->delay(now()->addMinutes(self::abandonAfterMinutes($workspace)));
    }

    protected static function workspaceFor(Conversation $conversation): ?Workspace
    {
        $conversation->loadMissing('page.workspace');

        return $conversation->page?->workspace;
    }

    protected static function session(Conversation $conversation): CartSession
    {
        return CartSession::firstOrCreate(
            ['conversation_id' => $conversation->id],
            [
                'workspace_id' => $conversation->page->workspace_id,
                'status' => 'active',
                'items' => [],
                'last_activity_at' => now(),
            ]
        );
    }
}
