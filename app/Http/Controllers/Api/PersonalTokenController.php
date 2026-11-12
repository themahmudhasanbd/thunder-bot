<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Self-service personal API tokens (Sanctum). Tokens inherit the user's
 * role — no separate scope system. The plaintext token is shown exactly
 * once at creation; listings never include it.
 */
class PersonalTokenController extends Controller
{
    public function index(Request $request)
    {
        $tokens = $request->user()->tokens()
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'abilities' => $t->abilities,
                'mcp_daily_budget' => $t->mcp_daily_budget,
                'last_used_at' => $t->last_used_at?->toDateTimeString(),
                'expires_at' => $t->expires_at?->toDateTimeString(),
                'created_at' => $t->created_at?->toDateTimeString(),
            ])->values();

        return response()->json(['tokens' => $tokens]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'abilities' => ['sometimes', 'array', 'max:10'],
            'abilities.*' => ['string', Rule::in(['*', 'mcp:read', 'mcp:write'])],
        ]);

        // Default honors the admin-configured platform setting
        // (token_lifetime_days, default 90) instead of a hardcoded 90.
        $days = (int) ($data['expires_in_days'] ?? AuthController::tokenLifetimeDays());
        $abilities = $data['abilities'] ?? ['*'];
        $token = $request->user()->createToken(
            $data['name'],
            $abilities,
            now()->addDays($days)
        );

        return response()->json([
            'token' => $token->plainTextToken,
            'id' => $token->accessToken->id,
            'name' => $token->accessToken->name,
            'expires_at' => $token->accessToken->expires_at?->toDateTimeString(),
        ], 201);
    }

    public function destroy(Request $request, string $id)
    {
        $token = $request->user()->tokens()->find($id);

        if (!$token) {
            return response()->json(['message' => 'Token not found.'], 404);
        }

        $token->delete();

        return response()->noContent();
    }
}
