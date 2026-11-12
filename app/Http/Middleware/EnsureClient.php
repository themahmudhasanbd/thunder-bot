<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Allows only users with role=client who are assigned to a workspace.
 * Controllers scope every query to $request->user()->workspace_id.
 */
class EnsureClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || $user->role !== 'client') {
            return response()->json(['message' => 'Forbidden. Client access required.'], 403);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        if (empty($user->workspace_id)) {
            return response()->json(['message' => 'Forbidden. No workspace assigned to this account.'], 403);
        }

        // Ability gate: client dashboard APIs need a full-access token.
        // Tokens minted with restricted abilities (mcp:read / mcp:write)
        // are scoped to the /mcp endpoint (EnsureMcpAccess) and must not
        // double as dashboard API tokens. Login tokens and default
        // personal tokens carry '*' and are unaffected.
        if (!$user->tokenCan('*')) {
            return response()->json(['message' => 'Forbidden. This endpoint requires a full-access token.'], 403);
        }

        return $next($request);
    }
}
