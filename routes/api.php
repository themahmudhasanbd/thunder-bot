<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Thunder Bot dashboard API
|--------------------------------------------------------------------------
| Token auth via Laravel Sanctum. All dashboard calls send:
|   Authorization: Bearer <token>
*/

// Public liveness check.
Route::get('/health', [HealthController::class, 'check'])->middleware('throttle:60,1');

// Brute-force protected login.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

// Public account recovery (no user enumeration — always {ok:true}).
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1,password-reset');
Route::post('/auth/2fa/verify', [\App\Http\Controllers\Api\TwoFactorController::class, 'verify'])->middleware('throttle:5,1');
Route::post('/auth/google', [AuthController::class, 'loginWithGoogle'])->middleware('throttle:10,1');

// Meta OAuth callback + pending-page picker (public — validated by
// signed state / one-time connect token, throttled).
Route::get('/client/pages/callback', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'callback'])
    ->middleware('throttle:30,1');
Route::get('/client/pages/pending', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'pending'])
    ->middleware('throttle:60,1');

// Public payment page (signed token, throttled — no auth).
Route::get('/pay/{token}', [\App\Http\Controllers\Api\PublicPayController::class, 'show'])
    ->middleware('throttle:60,1');
Route::post('/pay/{token}/confirm', [\App\Http\Controllers\Api\PublicPayController::class, 'confirm'])
    ->middleware('throttle:10,1');

// MCP server (Streamable HTTP): JSON-RPC 2.0 over POST /mcp.
// Auth: Sanctum Bearer personal token + mcp.abilities (mcp:read, client role).
Route::post('/mcp', [\App\Http\Controllers\Api\McpController::class, 'handle'])
    ->middleware(['auth:sanctum', 'throttle:60,1,mcp', 'mcp']);

Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Account self-service.
    Route::post('/auth/password', [AuthController::class, 'password'])->middleware('throttle:5,1,password-change');
    Route::put('/auth/profile', [AuthController::class, 'profile']);

    // Two-factor authentication (opt-in TOTP).
    Route::post('/auth/2fa/setup', [\App\Http\Controllers\Api\TwoFactorController::class, 'setup']);
    Route::post('/auth/2fa/confirm', [\App\Http\Controllers\Api\TwoFactorController::class, 'confirm']);
    Route::post('/auth/2fa/disable', [\App\Http\Controllers\Api\TwoFactorController::class, 'disable']);
    Route::post('/auth/2fa/backup-codes/regenerate', [\App\Http\Controllers\Api\TwoFactorController::class, 'regenerateBackupCodes']);

    // Personal API tokens.
    Route::get('/auth/tokens', [\App\Http\Controllers\Api\PersonalTokenController::class, 'index']);
    Route::post('/auth/tokens', [\App\Http\Controllers\Api\PersonalTokenController::class, 'store'])->middleware('throttle:10,1,personal-tokens');
    Route::delete('/auth/tokens/{id}', [\App\Http\Controllers\Api\PersonalTokenController::class, 'destroy']);

    // ---- Thunder Nexus admins: full platform management ----
    Route::prefix('admin')->middleware('admin')->group(function () {
        Route::apiResource('workspaces', \App\Http\Controllers\Api\Admin\WorkspaceController::class);
        Route::apiResource('workspaces.pages', \App\Http\Controllers\Api\Admin\PageController::class);
        Route::apiResource('workspaces.product-sources', \App\Http\Controllers\Api\Admin\ProductSourceController::class);

        Route::apiResource('plans', \App\Http\Controllers\Api\Admin\PlanController::class);
        Route::get('subscriptions', [\App\Http\Controllers\Api\Admin\SubscriptionController::class, 'index']);
        Route::post('workspaces/{workspace}/subscription/cancel', [\App\Http\Controllers\Api\Admin\SubscriptionController::class, 'cancel']);
        Route::post('workspaces/{workspace}/subscription/change-plan', [\App\Http\Controllers\Api\Admin\SubscriptionController::class, 'changePlan']);

        // ---- Billing: invoices, payment claims, receipts, audit, overview ----
        Route::get('billing/overview', [\App\Http\Controllers\Api\Admin\BillingOverviewController::class, 'index']);
        Route::get('billing/audit', [\App\Http\Controllers\Api\Admin\BillingAuditController::class, 'index']);
        Route::get('payment-claims', [\App\Http\Controllers\Api\Admin\PaymentClaimController::class, 'index']);
        Route::post('payment-claims/{payment}/verify', [\App\Http\Controllers\Api\Admin\PaymentClaimController::class, 'verify']);
        Route::post('payment-claims/{payment}/reject', [\App\Http\Controllers\Api\Admin\PaymentClaimController::class, 'reject']);
        Route::get('invoices', [\App\Http\Controllers\Api\Admin\InvoiceController::class, 'index']);
        Route::post('invoices', [\App\Http\Controllers\Api\Admin\InvoiceController::class, 'store']);
        Route::post('invoices/{invoice}/void', [\App\Http\Controllers\Api\Admin\InvoiceController::class, 'void']);
        Route::get('platform-settings', [\App\Http\Controllers\Api\Admin\PlatformSettingController::class, 'index']);
        Route::put('platform-settings', [\App\Http\Controllers\Api\Admin\PlatformSettingController::class, 'update']);

        // Personal API token guardrails (per-token MCP daily budget override).
        Route::patch('tokens/{id}', [\App\Http\Controllers\Api\Admin\TokenController::class, 'update']);
        Route::post('uddoktapay/test-connection', [\App\Http\Controllers\Api\Admin\UddoktaPayController::class, 'testConnection'])
            ->middleware('throttle:10,1,uddoktapay-test');
        Route::put('workspaces/{workspace}/subscription', [\App\Http\Controllers\Api\Admin\SubscriptionController::class, 'upsert']);
        Route::get('workspaces/{workspace}/usage', [\App\Http\Controllers\Api\Admin\SubscriptionController::class, 'usage']);
        Route::get('adapters', [\App\Http\Controllers\Api\Admin\AdapterController::class, 'index']);
        Route::get('conversations', [\App\Http\Controllers\Api\Admin\ConversationController::class, 'index']);
        Route::get('conversations/{conversation}', [\App\Http\Controllers\Api\Admin\ConversationController::class, 'show']);
        Route::post('conversations/{conversation}/reply', [\App\Http\Controllers\Api\Admin\ConversationController::class, 'reply']);
        Route::get('handoffs', [\App\Http\Controllers\Api\Admin\HandoffController::class, 'index']);

        Route::get('orders/export', [\App\Http\Controllers\Api\Admin\OrderController::class, 'export'])
            ->middleware('throttle:10,1,export');
        Route::get('orders', [\App\Http\Controllers\Api\Admin\OrderController::class, 'index']);
        Route::put('orders/{order}', [\App\Http\Controllers\Api\Admin\OrderController::class, 'update']);

        Route::get('users', [\App\Http\Controllers\Api\Admin\UserController::class, 'index']);
        Route::post('users', [\App\Http\Controllers\Api\Admin\UserController::class, 'store']);
        Route::put('users/{user}', [\App\Http\Controllers\Api\Admin\UserController::class, 'update']);

        Route::get('queue', [\App\Http\Controllers\Api\Admin\QueueController::class, 'index']);
        Route::post('queue/retry/{id}', [\App\Http\Controllers\Api\Admin\QueueController::class, 'retry']);

        Route::get('analytics', [\App\Http\Controllers\Api\Admin\AnalyticsController::class, 'index']);
        Route::get('analytics/usage', [\App\Http\Controllers\Api\Admin\AnalyticsController::class, 'usage']);
    });

    // ---- Clients: strictly scoped to their own workspace ----
    Route::prefix('client')->middleware('client')->group(function () {
        Route::get('overview', [\App\Http\Controllers\Api\Client\OverviewController::class, 'show']);

        Route::get('pages', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'index']);
        Route::post('pages/connect', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'connect']);
        Route::post('pages', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'store']);
        Route::put('pages/{page}', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'update']);
        Route::delete('pages/{page}', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'destroy']);
        Route::get('pages/{page}/profile', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'showProfile']);
        Route::put('pages/{page}/profile', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'updateProfile']);
        Route::post('pages/{page}/repair-webhook', [\App\Http\Controllers\Api\Client\PageConnectController::class, 'repairWebhook']);

        Route::get('product-source', [\App\Http\Controllers\Api\Client\ProductSourceController::class, 'show']);
        Route::put('product-source', [\App\Http\Controllers\Api\Client\ProductSourceController::class, 'update']);
        Route::get('product-source/export', [\App\Http\Controllers\Api\Client\ProductSourceController::class, 'export']);
        Route::post('product-source/import', [\App\Http\Controllers\Api\Client\ProductSourceController::class, 'import'])->middleware('throttle:10,1,catalog-import');
        Route::post('product-source/products/bulk-delete', [\App\Http\Controllers\Api\Client\ProductSourceController::class, 'bulkDeleteProducts']);
        Route::post('product-source/ai-import', [\App\Http\Controllers\Api\Client\ProductSourceController::class, 'aiImport'])->middleware('throttle:5,1,ai-import');
        Route::post('product-source/ai-import/confirm', [\App\Http\Controllers\Api\Client\ProductSourceController::class, 'aiImportConfirm'])->middleware('throttle:10,1,ai-import-confirm');
        Route::get('product-source/imports', [\App\Http\Controllers\Api\Client\ProductSourceController::class, 'importHistory']);

        Route::get('orders/export', [\App\Http\Controllers\Api\Client\OrderController::class, 'export'])
            ->middleware('throttle:10,1,export');
        Route::get('orders', [\App\Http\Controllers\Api\Client\OrderController::class, 'index']);
        Route::get('orders/{order}', [\App\Http\Controllers\Api\Client\OrderController::class, 'show']);
        Route::put('orders/{order}', [\App\Http\Controllers\Api\Client\OrderController::class, 'update']);

        Route::get('conversations', [\App\Http\Controllers\Api\Client\ConversationController::class, 'index']);
        Route::get('conversations/{conversation}', [\App\Http\Controllers\Api\Client\ConversationController::class, 'show']);
        Route::put('conversations/{conversation}', [\App\Http\Controllers\Api\Client\ConversationController::class, 'update']);
        Route::post('conversations/{conversation}/reply', [\App\Http\Controllers\Api\Client\ConversationController::class, 'reply'])->middleware('throttle:30,1,conversation-reply');
        Route::get('handoffs', [\App\Http\Controllers\Api\Client\HandoffController::class, 'index']);
        Route::post('handoffs/bulk-resolve', [\App\Http\Controllers\Api\Client\HandoffController::class, 'bulkResolve']);
        Route::post('handoffs/{handoff}/resolve', [\App\Http\Controllers\Api\Client\HandoffController::class, 'resolve']);

        Route::post('playground/chat', [\App\Http\Controllers\Api\Client\PlaygroundController::class, 'chat'])->middleware('throttle:30,1,playground');

        Route::get('billing', [\App\Http\Controllers\Api\Client\BillingController::class, 'show']);
        Route::get('billing/payment-instructions', [\App\Http\Controllers\Api\Client\BillingController::class, 'paymentInstructions']);
        Route::post('payment-claims', [\App\Http\Controllers\Api\Client\PaymentClaimController::class, 'store'])->middleware('throttle:10,1,payment-claim');
        Route::get('invoices', [\App\Http\Controllers\Api\Client\InvoiceController::class, 'index']);
        Route::post('invoices/{invoice}/pay-online', [\App\Http\Controllers\Api\Client\InvoiceController::class, 'payOnline'])
            ->middleware('throttle:10,1,pay-online');
        Route::get('receipts', [\App\Http\Controllers\Api\Client\ReceiptController::class, 'index']);

        Route::get('settings', [\App\Http\Controllers\Api\Client\SettingsController::class, 'show']);
        Route::put('settings', [\App\Http\Controllers\Api\Client\SettingsController::class, 'update']);
        Route::post('settings/telegram-test', [\App\Http\Controllers\Api\Client\SettingsController::class, 'telegramTest']);

        Route::get('unanswered', [\App\Http\Controllers\Api\Client\UnansweredController::class, 'index']);
        Route::post('unanswered/bulk-resolve', [\App\Http\Controllers\Api\Client\UnansweredController::class, 'bulkResolve']);
        Route::post('unanswered/{unanswered}/resolve', [\App\Http\Controllers\Api\Client\UnansweredController::class, 'resolve']);
        Route::post('unanswered/{unanswered}/promote-faq', [\App\Http\Controllers\Api\Client\UnansweredController::class, 'promoteFaq']);

        Route::get('broadcasts', [\App\Http\Controllers\Api\Client\BroadcastController::class, 'index']);
        Route::post('broadcasts/preview', [\App\Http\Controllers\Api\Client\BroadcastController::class, 'preview'])->middleware('throttle:30,1,broadcast-preview');
        Route::post('broadcasts', [\App\Http\Controllers\Api\Client\BroadcastController::class, 'store'])->middleware('throttle:10,1,broadcasts');
        Route::get('broadcasts/{broadcast}', [\App\Http\Controllers\Api\Client\BroadcastController::class, 'show']);
        Route::post('broadcasts/{broadcast}/cancel', [\App\Http\Controllers\Api\Client\BroadcastController::class, 'cancel']);

        // Keyword triggers + drip sequences ("Automations").
        Route::get('automations/triggers', [\App\Http\Controllers\Api\Client\AutomationController::class, 'indexTriggers']);
        Route::post('automations/triggers', [\App\Http\Controllers\Api\Client\AutomationController::class, 'storeTrigger']);
        Route::patch('automations/triggers/{id}', [\App\Http\Controllers\Api\Client\AutomationController::class, 'updateTrigger']);
        Route::delete('automations/triggers/{id}', [\App\Http\Controllers\Api\Client\AutomationController::class, 'destroyTrigger']);
        Route::get('automations/sequences', [\App\Http\Controllers\Api\Client\AutomationController::class, 'indexSequences']);
        Route::post('automations/sequences', [\App\Http\Controllers\Api\Client\AutomationController::class, 'storeSequence']);
        Route::patch('automations/sequences/{id}', [\App\Http\Controllers\Api\Client\AutomationController::class, 'updateSequence']);
        Route::delete('automations/sequences/{id}', [\App\Http\Controllers\Api\Client\AutomationController::class, 'destroySequence']);
        Route::get('automations/comment-dms', [\App\Http\Controllers\Api\Client\AutomationController::class, 'indexCommentDms']);

        // Coupons.
        Route::get('coupons', [\App\Http\Controllers\Api\Client\CouponController::class, 'index']);
        Route::post('coupons', [\App\Http\Controllers\Api\Client\CouponController::class, 'store']);
        Route::put('coupons/{id}', [\App\Http\Controllers\Api\Client\CouponController::class, 'update']);
        Route::delete('coupons/{id}', [\App\Http\Controllers\Api\Client\CouponController::class, 'destroy']);
        Route::get('coupons/{id}/redemptions', [\App\Http\Controllers\Api\Client\CouponController::class, 'redemptions']);

        // Couriers (Steadfast / RedX / Pathao).
        Route::get('couriers/catalog', [\App\Http\Controllers\Api\Client\CourierController::class, 'catalog']);
        Route::post('couriers/test', [\App\Http\Controllers\Api\Client\CourierController::class, 'test'])->middleware('throttle:10,1,courier-test');
        Route::get('couriers/{provider}/lookup', [\App\Http\Controllers\Api\Client\CourierController::class, 'lookup']);
        Route::get('couriers', [\App\Http\Controllers\Api\Client\CourierController::class, 'index']);
        Route::post('couriers', [\App\Http\Controllers\Api\Client\CourierController::class, 'store']);
        Route::delete('couriers/{id}', [\App\Http\Controllers\Api\Client\CourierController::class, 'destroy']);
        Route::post('orders/{order}/ship', [\App\Http\Controllers\Api\Client\CourierController::class, 'ship']);
        Route::get('orders/{order}/tracking', [\App\Http\Controllers\Api\Client\CourierController::class, 'tracking']);
        Route::post('orders/{order}/cancel-shipment', [\App\Http\Controllers\Api\Client\CourierController::class, 'cancelShipment']);
        Route::post('orders/{order}/estimate-shipment', [\App\Http\Controllers\Api\Client\CourierController::class, 'estimate']);

        // Payments (bKash / Nagad / Rocket).
        Route::get('payment-methods', [\App\Http\Controllers\Api\Client\PaymentController::class, 'indexMethods']);
        Route::post('payment-methods', [\App\Http\Controllers\Api\Client\PaymentController::class, 'storeMethod']);
        Route::delete('payment-methods/{method}', [\App\Http\Controllers\Api\Client\PaymentController::class, 'destroyMethod']);
        Route::get('payment-requests', [\App\Http\Controllers\Api\Client\PaymentController::class, 'indexRequests']);
        Route::post('orders/{order}/payment-request', [\App\Http\Controllers\Api\Client\PaymentController::class, 'createForOrder']);
        Route::post('payment-requests/{paymentRequest}/verify', [\App\Http\Controllers\Api\Client\PaymentController::class, 'verify']);
        Route::post('payment-requests/{paymentRequest}/cancel', [\App\Http\Controllers\Api\Client\PaymentController::class, 'cancel']);

        // Abandoned carts.
        Route::get('carts', [\App\Http\Controllers\Api\Client\CartController::class, 'index']);
        Route::post('carts/{cartSession}/remind', [\App\Http\Controllers\Api\Client\CartController::class, 'remind']);

        Route::get('analytics', [\App\Http\Controllers\Api\Client\AnalyticsController::class, 'index']);
        Route::get('analytics/usage', [\App\Http\Controllers\Api\Client\AnalyticsController::class, 'usage']);
        Route::post('support-agent/chat', [\App\Http\Controllers\Api\Client\SupportAgentController::class, 'chat'])->middleware('throttle:30,1,support-agent');
        Route::get('onboarding', [\App\Http\Controllers\Api\Client\OnboardingController::class, 'show']);
    });
});
