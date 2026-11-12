<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlatformSetting;
use App\Services\ThunderBot\UddoktaPayService;
use Illuminate\Http\Request;

class PlatformSettingController extends Controller
{
    /**
     * Dashboard-managed keys. The UddoktaPay API key is write-only:
     * GET returns only a masked placeholder (uddoktapay_api_key_masked),
     * never the raw value.
     */
    public const MANAGED_KEYS = [
        'billing_payment_instructions',
        'uddoktapay_enabled',
        'uddoktapay_sandbox',
        'uddoktapay_base_url',
        'support_email',
        'platform_brand_name',
        'default_timezone',
        'announcement_enabled',
        'announcement_message',
        'token_lifetime_days',
        'mcp_daily_budget_default',
    ];

    public function index()
    {
        $pay = app(UddoktaPayService::class);

        return response()->json(['settings' => [
            'billing_payment_instructions' => PlatformSetting::get('billing_payment_instructions'),
            // Resolved values (platform_settings → .env → sandbox defaults).
            'uddoktapay_enabled' => $pay->isEnabled(),
            'uddoktapay_sandbox' => $pay->isSandbox(),
            'uddoktapay_base_url' => $pay->baseUrl(),
            'uddoktapay_api_key_masked' => $pay->maskedApiKey(),
            // Platform identity / ops.
            'support_email' => PlatformSetting::get('support_email'),
            'platform_brand_name' => PlatformSetting::get('platform_brand_name', 'Thunder Bot'),
            'default_timezone' => PlatformSetting::get('default_timezone', 'Asia/Dhaka'),
            'announcement_enabled' => (bool) PlatformSetting::get('announcement_enabled', false),
            'announcement_message' => PlatformSetting::get('announcement_message'),
            'token_lifetime_days' => (int) PlatformSetting::get('token_lifetime_days', 90),
            'mcp_daily_budget_default' => (int) PlatformSetting::get('mcp_daily_budget_default', 1000),
        ]]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'billing_payment_instructions' => ['sometimes', 'array'],
            'billing_payment_instructions.bkash' => ['nullable', 'string', 'max:64'],
            'billing_payment_instructions.nagad' => ['nullable', 'string', 'max:64'],
            'billing_payment_instructions.rocket' => ['nullable', 'string', 'max:64'],
            'billing_payment_instructions.note' => ['nullable', 'string', 'max:1000'],
            'uddoktapay_enabled' => ['sometimes', 'boolean'],
            'uddoktapay_sandbox' => ['sometimes', 'boolean'],
            'uddoktapay_base_url' => ['sometimes', 'nullable', 'string', 'max:255', 'url'],
            'uddoktapay_api_key' => ['sometimes', 'nullable', 'string', 'max:500'],
            'support_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'platform_brand_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'default_timezone' => ['sometimes', 'nullable', 'string', 'max:64'],
            'announcement_enabled' => ['sometimes', 'boolean'],
            'announcement_message' => ['sometimes', 'nullable', 'string', 'max:500'],
            'token_lifetime_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'mcp_daily_budget_default' => ['sometimes', 'integer', 'min:100', 'max:100000'],
        ]);

        $pay = app(UddoktaPayService::class);

        foreach (['billing_payment_instructions', 'uddoktapay_enabled', 'uddoktapay_sandbox', 'uddoktapay_base_url',
                  'support_email', 'platform_brand_name', 'default_timezone',
                  'announcement_enabled', 'announcement_message', 'token_lifetime_days',
                  'mcp_daily_budget_default'] as $key) {
            if (array_key_exists($key, $data)) {
                PlatformSetting::set($key, $data[$key]);
            }
        }

        // Write-only API key: replace only when a real new value arrives —
        // empty/missing (or the masked placeholder echoed back) keeps the
        // existing stored key.
        if (array_key_exists('uddoktapay_api_key', $data)) {
            $new = trim((string) $data['uddoktapay_api_key']);
            if ($new !== '' && $new !== $pay->maskedApiKey()) {
                PlatformSetting::set('uddoktapay_api_key', $new);
            }
        }

        return $this->index();
    }
}
