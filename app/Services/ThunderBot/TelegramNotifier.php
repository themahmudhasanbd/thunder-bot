<?php

namespace App\Services\ThunderBot;

use App\Models\Order;
use App\Models\Workspace;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Telegram notifications for store owners.
 *
 * Per-workspace config lives in workspace.settings:
 *   telegram_bot_token   (encrypted) — BotFather token
 *   telegram_chat_id               — chat/channel/group ID to notify
 *   telegram_notify_orders         — bool, default true when configured
 *   telegram_notify_ai_failures    — bool, default true when configured
 *
 * All sends are best-effort: failures are logged, never thrown, so a
 * Telegram outage can never break the Messenger pipeline.
 */
class TelegramNotifier
{
    public static function configured(Workspace $workspace): bool
    {
        return !empty(self::botToken($workspace)) && !empty($workspace->setting('telegram_chat_id'));
    }

    public static function botToken(Workspace $workspace): ?string
    {
        $encrypted = $workspace->setting('telegram_bot_token');
        if (empty($encrypted)) {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.telegram.bad_token', ['workspace_id' => $workspace->id]);

            return null;
        }
    }

    public static function wantsOrders(Workspace $workspace): bool
    {
        return self::configured($workspace) && $workspace->setting('telegram_notify_orders', true);
    }

    public static function wantsAiFailures(Workspace $workspace): bool
    {
        return self::configured($workspace) && $workspace->setting('telegram_notify_ai_failures', true);
    }

    public static function wantsHandoffs(Workspace $workspace): bool
    {
        return self::configured($workspace) && $workspace->setting('handoff_notify_telegram', true);
    }

    /**
     * New COD order alert.
     */
    public static function notifyOrder(Workspace $workspace, Order $order): void
    {
        if (!self::wantsOrders($workspace)) {
            return;
        }

        $lines = [
            '🧾 <b>New order ' . e($order->order_number) . '</b>',
            'Total: ' . e($order->currency ?? '৳') . number_format((float) $order->total, 2),
        ];

        foreach (array_slice($order->items ?? [], 0, 10) as $item) {
            $lines[] = '• ' . e($item['name'] ?? 'Item') . ' × ' . (int) ($item['qty'] ?? 1);
        }

        $lines[] = '';
        $lines[] = '👤 ' . e($order->customer_name ?? '—');
        $lines[] = '📞 <code>' . e($order->customer_phone ?? '—') . '</code>';
        if (!empty($order->customer_address)) {
            $lines[] = '📍 ' . e(mb_substr($order->customer_address, 0, 200));
        }

        self::send($workspace, implode("\n", $lines));
    }

    /**
     * AI pipeline failure alert (provider error, brain exception, ...).
     */
    public static function notifyAiFailure(Workspace $workspace, string $context, string $error): void
    {
        if (!self::wantsAiFailures($workspace)) {
            return;
        }

        self::send($workspace, implode("\n", [
            '⚠️ <b>Thunder Bot AI failure</b>',
            'Context: ' . e(mb_substr($context, 0, 200)),
            'Error: ' . e(mb_substr($error, 0, 300)),
        ]));
    }

    /**
     * Human-handoff alert (AI flagged handoff_to_human).
     */
    public static function notifyHandoff(Workspace $workspace, \App\Models\Conversation $conversation, string $reason): void
    {
        if (!self::wantsHandoffs($workspace)) {
            return;
        }

        self::send($workspace, implode("\n", [
            '🙋 <b>Human handoff requested</b>',
            'Reason: '.e(mb_substr($reason, 0, 200)),
            'PSID: <code>'.e($conversation->psid).'</code>',
            'Page: '.e($conversation->page?->name ?? '—'),
        ]));
    }

    /**
     * Raw send. Returns true on success. Never throws.
     */
    public static function send(Workspace $workspace, string $html): bool
    {
        $token = self::botToken($workspace);
        $chatId = $workspace->setting('telegram_chat_id');

        if (empty($token) || empty($chatId)) {
            return false;
        }

        try {
            $response = Http::timeout(10)->post(
                "https://api.telegram.org/bot{$token}/sendMessage",
                [
                    'chat_id' => $chatId,
                    'text' => $html,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]
            );

            if (!$response->successful()) {
                Log::warning('thunderbot.telegram.send_failed', [
                    'workspace_id' => $workspace->id,
                    'status' => $response->status(),
                ]);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('thunderbot.telegram.send_failed', [
                'workspace_id' => $workspace->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
