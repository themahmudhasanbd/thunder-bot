<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates the /mcp endpoint: the caller needs a personal API token carrying
 * the mcp:read ability (or the '*' wildcard), a client role, an active
 * account and an assigned workspace. Admin-role tokens are rejected —
 * admin MCP is a later phase; this keeps the blast radius merchant-scoped.
 */
class EnsureMcpAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user || !$user->tokenCan('mcp:read')) {
            return response()->json([
                'message' => 'Forbidden. This endpoint requires a personal API token with the mcp:read ability.',
                'code' => 'mcp_ability_required',
            ], 403);
        }

        if ($user->role !== 'client') {
            return response()->json([
                'message' => 'Forbidden. MCP access is merchant-scoped in this phase.',
                'code' => 'mcp_client_only',
            ], 403);
        }

        if (!$user->is_active) {
            return response()->json(['message' => 'This account has been deactivated.'], 403);
        }

        if (empty($user->workspace_id)) {
            return response()->json(['message' => 'Forbidden. No workspace assigned to this account.'], 403);
        }

        return $next($request);
    }
}
