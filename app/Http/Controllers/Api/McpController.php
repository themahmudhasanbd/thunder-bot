<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\McpToolCall;
use App\Models\PlatformSetting;
use App\Services\ThunderBot\McpToolException;
use App\Services\ThunderBot\McpToolRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Thunder Bot MCP server — Streamable HTTP transport.
 *
 * Single endpoint: POST /mcp accepts JSON-RPC 2.0 with methods
 * initialize, notifications/initialized, ping, tools/list, tools/call.
 * Auth: Sanctum Bearer personal token + EnsureMcpAccess middleware
 * (mcp:read ability, client role). Stateless: no session required,
 * Mcp-Session-Id is accepted and echoed but not enforced.
 */
class McpController extends Controller
{
    public function handle(Request $request)
    {
        $payload = $request->json()->all();

        if (!is_array($payload) || !isset($payload['jsonrpc'], $payload['method'])) {
            return $this->error(null, -32600, 'Invalid Request: expected JSON-RPC 2.0 with jsonrpc and method.');
        }

        $id = $payload['id'] ?? null;
        $method = $payload['method'];
        $params = $payload['params'] ?? [];

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'notifications/initialized' => null,
                'ping' => (object) [],
                'tools/list' => $this->toolsList(),
                'tools/call' => $this->toolsCall($params, $request),
                default => throw new McpToolException(-32601, "Method not found: {$method}.", 404),
            };
        } catch (McpToolException $e) {
            return $this->error($id, $e->jsonRpcCode, $e->getMessage(), $e->data ? array_merge(['rest_code' => $e->restCode], $e->data) : ['rest_code' => $e->restCode]);
        } catch (ValidationException $e) {
            return $this->error($id, -32602, 'Invalid params: '.$e->validator->errors()->first(), [
                'rest_code' => 422,
                'errors' => $e->validator->errors()->toArray(),
            ]);
        } catch (\Throwable $e) {
            Log::error('MCP /mcp error', ['method' => $method, 'error' => $e->getMessage()]);
            $debug = config('app.debug') ? ['exception' => get_class($e)] : [];

            return $this->error($id, -32603, 'Internal error.', array_merge(['rest_code' => 500], $debug));
        }

        // Notifications get 202 with no body.
        if ($result === null) {
            return response()->noContent(202);
        }

        $response = ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];

        if ($sessionId = $request->header('Mcp-Session-Id')) {
            return response()->json($response)->header('Mcp-Session-Id', $sessionId);
        }

        return response()->json($response);
    }

    protected function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => $requested ?? '2025-06-18',
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => ['name' => 'thunder-bot', 'version' => '1.0.0'],
        ];
    }

    protected function toolsList(): array
    {
        $tools = array_map(function (array $def) {
            return [
                'name' => $def['name'],
                'description' => $def['description'],
                'inputSchema' => $def['inputSchema'],
            ];
        }, McpToolRegistry::definitions());

        return ['tools' => $tools];
    }

    protected function toolsCall(array $params, Request $request): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];

        if (!is_string($name) || $name === '') {
            throw new McpToolException(-32602, 'Missing required param: name.', 422);
        }

        if (!is_array($args)) {
            throw new McpToolException(-32602, 'Param arguments must be an object.', 422);
        }

        $user = $request->user();
        $started = (int) (microtime(true) * 1000);
        $status = 'ok';
        $errorCode = null;

        try {
            // Phase 2 guards: per-token daily budget (runaway-agent-loop
            // guard) and a stricter per-minute bucket for write tools.
            $this->checkDailyBudget($user);
            $this->checkWriteThrottle($user, $name);

            return McpToolRegistry::call($name, $args, $user);
        } catch (McpToolException $e) {
            $status = 'error';
            $errorCode = (string) $e->jsonRpcCode;
            throw $e;
        } catch (\Throwable $e) {
            $status = 'error';
            $errorCode = '-32603';
            throw $e;
        } finally {
            $this->audit($request, $user, $name, $args, $status, $errorCode, $started);
        }
    }

    /**
     * Per-token daily tool-call budget. A per-token override
     * (personal_access_tokens.mcp_daily_budget) wins; otherwise the
     * platform default (mcp_daily_budget_default, 1000).
     */
    protected function checkDailyBudget($user): void
    {
        $token = $user->currentAccessToken();
        $budget = ($token && $token->mcp_daily_budget)
            ? (int) $token->mcp_daily_budget
            : (int) PlatformSetting::get('mcp_daily_budget_default', 1000);

        $used = McpToolCall::where('token_id', $token?->getKey())
            ->whereDate('created_at', today())
            ->count();

        if ($used >= max(1, $budget)) {
            throw new McpToolException(
                -32029,
                "Daily MCP tool-call budget exceeded ({$used}/{$budget} used). The budget resets at midnight.",
                429,
                [
                    'budget' => $budget,
                    'used' => $used,
                    'retry_after' => max(1, now()->endOfDay()->timestamp - now()->timestamp),
                ]
            );
        }
    }

    /**
     * Write tools are limited to 10 calls/minute per token (plan §2),
     * on top of the 60/min route throttle.
     */
    protected function checkWriteThrottle($user, string $tool): void
    {
        if (!McpToolRegistry::isWriteTool($tool)) {
            return;
        }

        $key = 'mcp-write:'.$user->currentAccessToken()?->getKey();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw new McpToolException(
                -32029,
                'Write tools are limited to 10 calls per minute.',
                429,
                ['retry_after' => RateLimiter::availableIn($key)]
            );
        }
        RateLimiter::hit($key, 60);
    }

    protected function audit(Request $request, $user, string $tool, array $args, string $status, ?string $errorCode, int $started): void
    {
        try {
            McpToolCall::create([
                'token_id' => $user->currentAccessToken()?->id,
                'user_id' => $user->id,
                'workspace_id' => $user->workspace_id,
                'tool_name' => $tool,
                'args_json' => $args,
                'duration_ms' => max(0, (int) (microtime(true) * 1000) - $started),
                'status' => $status,
                'error_code' => $errorCode,
                'ip' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('MCP audit write failed', ['error' => $e->getMessage()]);
        }
    }

    protected function error($id, int $code, string $message, array $data = []): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => array_filter([
                'code' => $code,
                'message' => $message,
                'data' => $data ?: null,
            ], fn ($v) => $v !== null),
        ]);
    }
}
