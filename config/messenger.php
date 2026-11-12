<?php

return [
    // Meta app (shared across all client pages)
    'app_id' => env('MESSENGER_APP_ID'),
    'app_secret' => env('MESSENGER_APP_SECRET'),
    'verify_token' => env('MESSENGER_VERIFY_TOKEN'),
    'graph_version' => env('MESSENGER_GRAPH_VERSION', 'v25.0'),
    'oauth_redirect_uri' => env(
        'MESSENGER_OAUTH_REDIRECT_URI',
        'https://bot.thundernexus.com/api/client/pages/callback'
    ),

    // AI brain: Boss's OmniRoute gateway (OpenAI-compatible). Falls back
    // to OpenRouter when AI_BASE_URL points at openrouter.ai.
    'ai_model' => env('AI_MODEL', 'openai/gpt-4o-mini'),
    'ai_vision_model' => env('AI_VISION_MODEL', 'auto/best-vision'),

    /*
     * Estimated AI pricing in USD per 1M tokens, used for per-client
     * cost analytics. These are estimates — the gateway may bill
     * differently; the dashboard labels costs as estimated.
     */
    'ai_pricing' => [
        'default' => ['input' => 0.50, 'output' => 1.50],
        'gemini-3.7-flash-high' => ['input' => 0.10, 'output' => 0.40],
        'auto/best-chat' => ['input' => 0.50, 'output' => 1.50],
        'auto/best-vision' => ['input' => 1.00, 'output' => 2.00],
        'auto/chat' => ['input' => 0.50, 'output' => 1.50],
        'auto/vision' => ['input' => 1.00, 'output' => 2.00],
        'openai/gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60],
    ],
    'ai_base_url' => env('AI_BASE_URL', 'https://openrouter.ai/api/v1'),
    'ai_key' => env('AI_API_KEY', env('OPENROUTER_API_KEY')),
    'history_limit' => (int) env('AI_HISTORY_LIMIT', 10),
    'max_tool_iterations' => (int) env('AI_MAX_TOOL_ITERATIONS', 3),

    // Product source adapters: product_sources.type => adapter class.
    // A new backend (shopify, woocommerce, ...) only needs a class
    // implementing ProductSourceAdapter plus one line here.
    'product_source_adapters' => [
        'manual' => \App\Services\ThunderBot\ManualCatalogAdapter::class,
    ],
];
