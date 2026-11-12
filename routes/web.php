<?php

use App\Http\Controllers\MessengerWebhookController;
use App\Http\Controllers\UddoktaPayWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});


// Thunder Bot — Meta Messenger webhook
Route::get('/webhooks/messenger', [MessengerWebhookController::class, 'verify'])->middleware('throttle:60,1');
Route::post('/webhooks/messenger', [MessengerWebhookController::class, 'handle'])->middleware('throttle:120,1');

// Thunder Bot — UddoktaPay payment webhook (API-key header auth, server-side re-verification)
Route::post('/webhooks/uddoktapay', [UddoktaPayWebhookController::class, 'handle'])->middleware('throttle:120,1');

// MCP server (Streamable HTTP): JSON-RPC 2.0 over POST /mcp (documented public URL).
// Served via nginx direct FastCGI (no /api prefix). Same controller + middleware as /api/mcp.
Route::post('/mcp', [\App\Http\Controllers\Api\McpController::class, 'handle'])
    ->middleware(['auth:sanctum', 'throttle:60,1,mcp', 'mcp']);
