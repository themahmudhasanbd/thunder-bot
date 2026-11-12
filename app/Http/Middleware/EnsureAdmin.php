<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Allows only active users with role=admin. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || $user->role !== 'admin') {
            return response()->json(['message' => 'Forbidden. Admin access required.'], 403);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        // Ability gate: admin APIs need a full-access token. A personal
        // token minted with restricted abilities (e.g. mcp:read) must not
        // be usable on admin routes even when it belongs to an admin —
        // otherwise the ability system is decorative. Login tokens and
        // default personal tokens carry '*' and are unaffected.
        if (!$user->tokenCan('*')) {
            return response()->json(['message' => 'Forbidden. This endpoint requires a full-access token.'], 403);
        }

        return $next($request);
    }
}
