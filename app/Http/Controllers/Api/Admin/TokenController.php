<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Admin management of personal API tokens (platform operators only).
 * Lets admins tune per-token MCP guardrails — currently the daily
 * tool-call budget override (null = platform default).
 */
class TokenController extends Controller
{
    public function update(Request $request, string $id)
    {
        $data = $request->validate([
            'mcp_daily_budget' => ['nullable', 'integer', 'min:100', 'max:100000'],
        ]);

        $token = PersonalAccessToken::findOrFail($id);
        // Direct assignment: Sanctum's PersonalAccessToken::$fillable does
        // not include mcp_daily_budget, so update() would silently ignore it.
        $token->mcp_daily_budget = $data['mcp_daily_budget'] ?? null;
        $token->save();

        return response()->json(['token' => [
            'id' => $token->id,
            'name' => $token->name,
            'tokenable_type' => $token->tokenable_type,
            'tokenable_id' => $token->tokenable_id,
            'abilities' => $token->abilities,
            'mcp_daily_budget' => $token->mcp_daily_budget,
            'last_used_at' => $token->last_used_at?->toDateTimeString(),
            'expires_at' => $token->expires_at?->toDateTimeString(),
        ]]);
    }
}
