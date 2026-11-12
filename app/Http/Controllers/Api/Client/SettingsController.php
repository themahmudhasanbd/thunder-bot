<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Services\ThunderBot\TelegramNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class SettingsController extends Controller
{
    public function show(Request $request)
    {
        $workspace = $request->user()->workspace;

        return response()->json(['settings' => $this->shape($workspace)]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'business_name' => ['nullable', 'string', 'max:255'],
            'handoff_notification_email' => ['nullable', 'email', 'max:255'],
            'telegram_bot_token' => ['nullable', 'string', 'max:255'],
            'telegram_chat_id' => ['nullable', 'string', 'max:64'],
            'telegram_notify_orders' => ['nullable', 'boolean'],
            'telegram_notify_ai_failures' => ['nullable', 'boolean'],
            'reply_delay_seconds' => ['nullable', 'integer', 'min:0', 'max:300'],
            'human_pause_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'business_phone' => ['nullable', 'string', 'max:32'],
            'business_address' => ['nullable', 'string', 'max:500'],
            'business_website' => ['nullable', 'string', 'max:255'],
            'business_hours' => ['nullable', 'string', 'max:2000'],
            'delivery_policy' => ['nullable', 'string', 'max:1000'],
            'payment_methods' => ['nullable', 'string', 'max:500'],
            'comment_dm_enabled' => ['nullable', 'boolean'],
            'comment_dm_keywords' => ['nullable', 'string', 'max:500'],
            'comment_dm_message' => ['nullable', 'string', 'max:1000'],
            'comment_dm_hide_comment' => ['nullable', 'boolean'],
            'ad_ref_product_map' => ['nullable', 'string', 'max:2000', function ($attribute, $value, $fail) {
                $raw = trim((string) $value);
                if ($raw === '') {
                    return;
                }
                $decoded = json_decode($raw, true);
                if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                    $fail('The ad ref product map must be a valid JSON object, e.g. {"eid-sale": "Demo Backpack"}.');
                }
            }],
            'cart_recovery_enabled' => ['nullable', 'boolean'],
            'cart_recovery_message' => ['nullable', 'string', 'max:500'],
            // AI behavior / messaging copy
            'welcome_message' => ['nullable', 'string', 'max:500'],
            'fallback_message' => ['nullable', 'string', 'max:500'],
            'handoff_notify_email' => ['nullable', 'boolean'],
            'handoff_notify_telegram' => ['nullable', 'boolean'],
            'ai_temperature' => ['nullable', 'numeric', 'min:0', 'max:2'],
            'ai_max_tokens' => ['nullable', 'integer', 'min:100', 'max:4000'],
            'vision_temperature' => ['nullable', 'numeric', 'min:0', 'max:2'],
            'vision_max_tokens' => ['nullable', 'integer', 'min:100', 'max:2000'],
            // Off-hours / holiday
            'timezone' => ['nullable', 'string', 'max:64'],
            'off_hours_mode' => ['nullable', 'in:disabled,pause,away_message'],
            'away_message' => ['nullable', 'string', 'max:500'],
            'holiday_mode' => ['nullable', 'boolean'],
            'holiday_message' => ['nullable', 'string', 'max:500'],
            // Digest + notification preferences
            'notify_new_order' => ['nullable', 'boolean'],
            'notify_payment_request' => ['nullable', 'boolean'],
            'notify_subscription_warnings' => ['nullable', 'boolean'],
            'digest_enabled' => ['nullable', 'boolean'],
            'digest_frequency' => ['nullable', 'in:daily,weekly'],
            // Cart recovery tuning
            'cart_idle_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
            'cart_max_reminders' => ['nullable', 'integer', 'min:0', 'max:5'],
            'cart_reminder_delay_hours' => ['nullable', 'integer', 'min:1', 'max:72'],
            // Broadcasts
            'broadcast_daily_cap' => ['nullable', 'integer', 'min:10', 'max:100000'],
            // MCP: mask customer phone/address in MCP tool outputs.
            'mcp_redact_pii' => ['nullable', 'boolean'],
        ]);

        $workspace = $request->user()->workspace;

        // Encrypt the bot token at rest; empty string clears it.
        if (array_key_exists('telegram_bot_token', $data)) {
            $token = trim((string) $data['telegram_bot_token']);
            $data['telegram_bot_token'] = $token === '' ? null : Crypt::encryptString($token);
        }

        // Normalize the ad ref product map; empty string clears it.
        if (array_key_exists('ad_ref_product_map', $data)) {
            $map = trim((string) $data['ad_ref_product_map']);
            $data['ad_ref_product_map'] = $map === '' ? null : $map;
        }

        $workspace->updateSettings($data);

        return response()->json(['settings' => $this->shape($workspace)]);
    }

    /**
     * Send a test message to the configured Telegram chat.
     */
    public function telegramTest(Request $request)
    {
        $workspace = $request->user()->workspace;

        if (!TelegramNotifier::configured($workspace)) {
            return response()->json(['ok' => false, 'error' => 'Set a bot token and chat ID first.'], 422);
        }

        $ok = TelegramNotifier::send($workspace, '✅ <b>Thunder Bot</b> — Telegram notifications are working.');

        return response()->json(['ok' => $ok]);
    }

    protected function shape($workspace): array
    {
        $tokenSet = !empty($workspace->setting('telegram_bot_token'));

        return [
            'business_name' => $workspace->setting('business_name'),
            'handoff_notification_email' => $workspace->setting('handoff_notification_email'),
            'telegram_bot_token_set' => $tokenSet,
            'telegram_chat_id' => $workspace->setting('telegram_chat_id'),
            'telegram_notify_orders' => (bool) $workspace->setting('telegram_notify_orders', true),
            'telegram_notify_ai_failures' => (bool) $workspace->setting('telegram_notify_ai_failures', true),
            'reply_delay_seconds' => (int) $workspace->setting('reply_delay_seconds', 0),
            'human_pause_minutes' => (int) $workspace->setting('human_pause_minutes', 30),
            'business_phone' => $workspace->setting('business_phone'),
            'business_address' => $workspace->setting('business_address'),
            'business_website' => $workspace->setting('business_website'),
            'business_hours' => $workspace->setting('business_hours'),
            'delivery_policy' => $workspace->setting('delivery_policy'),
            'payment_methods' => $workspace->setting('payment_methods'),
            'comment_dm_enabled' => (bool) $workspace->setting('comment_dm_enabled', false),
            'comment_dm_keywords' => $workspace->setting('comment_dm_keywords', 'price,pp,দাম'),
            'comment_dm_message' => $workspace->setting('comment_dm_message'),
            'comment_dm_hide_comment' => (bool) $workspace->setting('comment_dm_hide_comment', false),
            'ad_ref_product_map' => $workspace->setting('ad_ref_product_map'),
            'cart_recovery_enabled' => (bool) $workspace->setting('cart_recovery_enabled', true),
            'cart_recovery_message' => $workspace->setting('cart_recovery_message'),
            // AI behavior / messaging copy
            'welcome_message' => $workspace->setting('welcome_message'),
            'fallback_message' => $workspace->setting('fallback_message'),
            'handoff_notify_email' => (bool) $workspace->setting('handoff_notify_email', true),
            'handoff_notify_telegram' => (bool) $workspace->setting('handoff_notify_telegram', true),
            'ai_temperature' => (float) $workspace->setting('ai_temperature', 0.4),
            'ai_max_tokens' => (int) $workspace->setting('ai_max_tokens', 800),
            'vision_temperature' => (float) $workspace->setting('vision_temperature', 0.2),
            'vision_max_tokens' => (int) $workspace->setting('vision_max_tokens', 400),
            // Off-hours / holiday
            'timezone' => $workspace->setting('timezone', 'Asia/Dhaka'),
            'off_hours_mode' => $workspace->setting('off_hours_mode', 'disabled'),
            'away_message' => $workspace->setting('away_message'),
            'holiday_mode' => (bool) $workspace->setting('holiday_mode', false),
            'holiday_message' => $workspace->setting('holiday_message'),
            // Digest + notification preferences
            'notify_new_order' => (bool) $workspace->setting('notify_new_order', true),
            'notify_payment_request' => (bool) $workspace->setting('notify_payment_request', true),
            'notify_subscription_warnings' => (bool) $workspace->setting('notify_subscription_warnings', true),
            'digest_enabled' => (bool) $workspace->setting('digest_enabled', false),
            'digest_frequency' => $workspace->setting('digest_frequency', 'daily'),
            // Cart recovery tuning
            'cart_idle_minutes' => (int) $workspace->setting('cart_idle_minutes', 60),
            'cart_max_reminders' => (int) $workspace->setting('cart_max_reminders', 2),
            'cart_reminder_delay_hours' => (int) $workspace->setting('cart_reminder_delay_hours', 20),
            // Broadcasts
            'broadcast_daily_cap' => (int) $workspace->setting('broadcast_daily_cap', 1000),
            // MCP
            'mcp_redact_pii' => (bool) $workspace->setting('mcp_redact_pii', false),
            // Platform-wide announcement (admin-managed; read-only here for the client banner).
            'announcement_enabled' => (bool) PlatformSetting::get('announcement_enabled', false),
            'announcement_message' => PlatformSetting::get('announcement_message'),
        ];
    }
}
