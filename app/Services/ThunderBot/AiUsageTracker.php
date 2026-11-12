<?php

namespace App\Services\ThunderBot;

use App\Models\AiUsageLog;
use App\Models\Conversation;
use Illuminate\Support\Facades\Log;

/**
 * Records per-workspace AI token usage + estimated cost.
 *
 * Every provider call that returns token usage is logged with the workspace,
 * conversation, model and kind (chat/vision/summary/memory) so each client
 * gets their own token / cost analytics. Costs are estimates from the
 * `messenger.ai_pricing` config (USD per 1M tokens) — the gateway may bill
 * differently; the dashboard labels them as estimated.
 */
class AiUsageTracker
{
    /**
     * Log one provider call. Never throws — usage tracking must not break chats.
     */
    public static function log(
        ?string $workspaceId,
        ?string $conversationId,
        ?string $model,
        ?array $usage,
        string $kind = 'chat',
    ): void {
        if (!$workspaceId) {
            return;
        }

        $prompt = (int) ($usage['prompt_tokens'] ?? 0);
        $completion = (int) ($usage['completion_tokens'] ?? 0);
        $total = (int) ($usage['total_tokens'] ?? ($prompt + $completion));

        if ($total <= 0 && $prompt <= 0 && $completion <= 0) {
            return;
        }

        try {
            AiUsageLog::create([
                'workspace_id' => $workspaceId,
                'conversation_id' => $conversationId,
                'kind' => in_array($kind, AiUsageLog::KINDS, true) ? $kind : 'chat',
                'model' => mb_substr((string) ($model ?? ''), 0, 120),
                'prompt_tokens' => $prompt,
                'completion_tokens' => $completion,
                'total_tokens' => $total,
                'estimated_cost_usd' => self::costFor((string) ($model ?? ''), $prompt, $completion),
            ]);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.usage.log_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Convenience: log from an AiResult + conversation.
     */
    public static function logResult(
        ?Conversation $conversation,
        ?AiResult $result,
        string $kind = 'chat',
    ): void {
        if (!$result || !$conversation) {
            return;
        }
        $workspaceId = $conversation->page?->workspace_id ?? $conversation->workspace_id ?? null;
        self::log($workspaceId, $conversation->id, $result->model, $result->usage, $kind);
    }

    /**
     * Estimated USD cost for a call. Pricing is per 1M tokens.
     */
    public static function costFor(string $model, int $promptTokens, int $completionTokens): float
    {
        $pricing = config('messenger.ai_pricing', []);
        $entry = $pricing[$model] ?? $pricing['default'] ?? ['input' => 0.5, 'output' => 1.5];

        $cost = ($promptTokens / 1_000_000) * (float) ($entry['input'] ?? 0)
            + ($completionTokens / 1_000_000) * (float) ($entry['output'] ?? 0);

        return round($cost, 6);
    }
}
