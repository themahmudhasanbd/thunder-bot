<?php

namespace App\Services\ThunderBot;

use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Page;

/**
 * Dashboard analytics: message volume, handoffs, orders,
 * median first-response time, plus sales attribution:
 * the conversation -> order funnel, AI vs human performance,
 * and per-day orders/revenue.
 *
 * Workspace-scoped or platform-wide.
 */
class AnalyticsService
{
    public static function build(?string $workspaceId, int $days = 30): array
    {
        $days = min(max($days, 1), 90);
        $since = now()->subDays($days)->startOfDay();

        $convQuery = Conversation::query();
        $msgQuery = Message::query();
        $orderQuery = Order::query();

        if ($workspaceId) {
            $pageIds = Page::where('workspace_id', $workspaceId)->pluck('id');
            $convQuery->whereIn('page_id', $pageIds);
            $msgQuery->whereHas('conversation', fn ($q) => $q->whereIn('page_id', $pageIds));
            $orderQuery->where('workspace_id', $workspaceId);
        }

        // ---- messages per day ----
        $rows = (clone $msgQuery)
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as d, direction, COUNT(*) as c')
            ->groupBy('d', 'direction')
            ->get();

        $byDay = [];
        foreach ($rows as $row) {
            $byDay[$row->d][$row->direction] = (int) $row->c;
        }

        $messagesPerDay = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $messagesPerDay[] = [
                'date' => $date,
                'inbound' => $byDay[$date]['in'] ?? 0,
                'outbound' => $byDay[$date]['out'] ?? 0,
            ];
        }

        // ---- totals ----
        $conversations = (clone $convQuery)->where('created_at', '>=', $since)->count();
        $messagesIn = (clone $msgQuery)->where('created_at', '>=', $since)->where('direction', 'in')->count();
        $messagesOut = (clone $msgQuery)->where('created_at', '>=', $since)->where('direction', 'out')->count();
        $handoffs = (clone $convQuery)->where('created_at', '>=', $since)->whereNotNull('handoff_notes')->count();
        $orders = (clone $orderQuery)->where('created_at', '>=', $since)->count();
        $ordersTotal = (float) (clone $orderQuery)->where('created_at', '>=', $since)->sum('total');

        // ---- attribution: conversation -> order funnel ----
        $convIds = (clone $convQuery)->where('created_at', '>=', $since)->pluck('id');

        // Engaged: the chat got at least one outbound reply (bot or human).
        $engagedConvIds = Message::whereIn('conversation_id', $convIds)
            ->where('direction', 'out')
            ->distinct()
            ->pluck('conversation_id');

        // Human-touched: a human admin replied, or the chat was handed off / parked with a human.
        $humanConvIds = Message::whereIn('conversation_id', $convIds)
            ->where('direction', 'out')
            ->where('sender', 'human')
            ->distinct()
            ->pluck('conversation_id')
            ->merge(
                (clone $convQuery)->where('created_at', '>=', $since)
                    ->where(fn ($q) => $q->where('status', 'human')->orWhereNotNull('handoff_notes'))
                    ->pluck('id')
            )->unique()->values();

        // Ordered: at least one order is linked to the conversation.
        $orderedConvIds = (clone $orderQuery)
            ->where('created_at', '>=', $since)
            ->whereNotNull('conversation_id')
            ->distinct()
            ->pluck('conversation_id');

        $engaged = $engagedConvIds->count();
        $ordered = $orderedConvIds->count();
        $humanTouched = $humanConvIds->count();

        $attributedOrders = (clone $orderQuery)->where('created_at', '>=', $since)->whereNotNull('conversation_id')->count();
        $attributedRevenue = (float) (clone $orderQuery)->where('created_at', '>=', $since)->whereNotNull('conversation_id')->sum('total');
        $unattributedOrders = (clone $orderQuery)->where('created_at', '>=', $since)->whereNull('conversation_id')->count();

        $aiOnlyConvIds = $orderedConvIds->diff($humanConvIds)->values();
        $aiOrders = (clone $orderQuery)->where('created_at', '>=', $since)->whereIn('conversation_id', $aiOnlyConvIds)->count();
        $aiRevenue = (float) (clone $orderQuery)->where('created_at', '>=', $since)->whereIn('conversation_id', $aiOnlyConvIds)->sum('total');
        $humanOrders = (clone $orderQuery)->where('created_at', '>=', $since)->whereIn('conversation_id', $humanConvIds)->count();
        $humanRevenue = (float) (clone $orderQuery)->where('created_at', '>=', $since)->whereIn('conversation_id', $humanConvIds)->sum('total');

        // ---- orders per day ----
        $orderRows = (clone $orderQuery)->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c, COALESCE(SUM(total), 0) as r')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $ordersPerDay = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $row = $orderRows->get($date);
            $ordersPerDay[] = [
                'date' => $date,
                'orders' => (int) ($row->c ?? 0),
                'revenue' => (float) ($row->r ?? 0),
            ];
        }

        // ---- median first response ----
        $medianFirstResponse = static::medianFirstResponseSeconds(
            (clone $convQuery)->where('created_at', '>=', $since)->pluck('id')
        );

        return [
            'range_days' => $days,
            'messages_per_day' => $messagesPerDay,
            'orders_per_day' => $ordersPerDay,
            'totals' => [
                'conversations' => $conversations,
                'messages_in' => $messagesIn,
                'messages_out' => $messagesOut,
                'handoffs' => $handoffs,
                'handoff_rate' => $conversations > 0 ? round($handoffs / $conversations, 4) : 0,
                'orders' => $orders,
                'orders_total' => $ordersTotal,
            ],
            'funnel' => [
                'started' => $conversations,
                'engaged' => $engaged,
                'ordered' => $ordered,
                'no_reply' => max(0, $conversations - $engaged),
                'reply_rate' => $conversations > 0 ? round($engaged / $conversations, 4) : 0,
                'conversion_rate' => $conversations > 0 ? round($ordered / $conversations, 4) : 0,
            ],
            'attribution' => [
                'attributed_orders' => $attributedOrders,
                'attributed_revenue' => $attributedRevenue,
                'unattributed_orders' => $unattributedOrders,
                'avg_order_value' => $orders > 0 ? round($ordersTotal / $orders, 2) : 0,
            ],
            'ai_vs_human' => [
                'ai_only_conversations' => max(0, $conversations - $humanTouched),
                'human_touched_conversations' => $humanTouched,
                'ai_orders' => $aiOrders,
                'ai_revenue' => $aiRevenue,
                'human_orders' => $humanOrders,
                'human_revenue' => $humanRevenue,
            ],
            'median_first_response_seconds' => $medianFirstResponse,
        ];
    }

    /**
     * Per conversation: first inbound message -> first later outbound
     * message. Median of those gaps in seconds, null when no data.
     */
    protected static function medianFirstResponseSeconds($conversationIds): ?float
    {
        $gaps = [];

        foreach ($conversationIds->chunk(200) as $chunk) {
            $grouped = Message::whereIn('conversation_id', $chunk)
                ->orderBy('created_at')
                ->get()
                ->groupBy('conversation_id');

            foreach ($grouped as $messages) {
                $firstIn = $messages->firstWhere('direction', 'in');
                if (! $firstIn) {
                    continue;
                }
                $firstOut = $messages->first(
                    fn ($m) => $m->direction === 'out' && $m->created_at->gt($firstIn->created_at)
                );
                if ($firstOut) {
                    $gaps[] = abs($firstOut->created_at->diffInSeconds($firstIn->created_at));
                }
            }
        }

        if ($gaps === []) {
            return null;
        }

        sort($gaps);
        $n = count($gaps);
        $mid = intdiv($n, 2);

        return $n % 2 === 1
            ? (float) $gaps[$mid]
            : (float) (($gaps[$mid - 1] + $gaps[$mid]) / 2);
    }

    /**
     * Per-workspace AI usage analytics: tokens, estimated cost, cost per
     * conversation, daily trends, model + kind breakdowns, and the top
     * conversations by token spend. Workspace-scoped or platform-wide.
     */
    public static function usageStats(?string $workspaceId, int $days = 30): array
    {
        $days = min(max($days, 1), 90);
        $since = now()->subDays($days)->startOfDay();

        $usageQuery = \App\Models\AiUsageLog::query();
        $convQuery = Conversation::query();
        $msgQuery = Message::query();

        if ($workspaceId) {
            $usageQuery->where('workspace_id', $workspaceId);
            $pageIds = Page::where('workspace_id', $workspaceId)->pluck('id');
            $convQuery->whereIn('page_id', $pageIds);
            $msgQuery->whereHas('conversation', fn ($q) => $q->whereIn('page_id', $pageIds));
        }

        $usageQuery->where('created_at', '>=', $since);

        $totals = (clone $usageQuery)
            ->selectRaw('COALESCE(SUM(prompt_tokens),0) as prompt_tokens, COALESCE(SUM(completion_tokens),0) as completion_tokens, COALESCE(SUM(total_tokens),0) as total_tokens, COALESCE(SUM(estimated_cost_usd),0) as cost_usd, COUNT(*) as calls, COUNT(DISTINCT conversation_id) as conversations')
            ->first();

        $totalTokens = (int) ($totals->total_tokens ?? 0);
        $costUsd = (float) ($totals->cost_usd ?? 0);
        $usageConversations = (int) ($totals->conversations ?? 0);

        $conversations = (clone $convQuery)->where('created_at', '>=', $since)->count();
        $messagesIn = (clone $msgQuery)->where('created_at', '>=', $since)->where('direction', 'in')->count();
        $messagesOut = (clone $msgQuery)->where('created_at', '>=', $since)->where('direction', 'out')->count();
        $messages = $messagesIn + $messagesOut;

        // ---- daily series ----
        $rows = (clone $usageQuery)
            ->selectRaw('DATE(created_at) as d, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(estimated_cost_usd),0) as cost, COUNT(DISTINCT conversation_id) as conversations')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $perDay = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->toDateString();
            $row = $rows[$date] ?? null;
            $perDay[] = [
                'date' => $date,
                'tokens' => (int) ($row->tokens ?? 0),
                'cost_usd' => round((float) ($row->cost ?? 0), 4),
                'conversations' => (int) ($row->conversations ?? 0),
            ];
        }

        // ---- model breakdown ----
        $byModel = (clone $usageQuery)
            ->selectRaw("COALESCE(NULLIF(model,''),'unknown') as model, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(estimated_cost_usd),0) as cost, COUNT(*) as calls")
            ->groupBy('model')
            ->orderByDesc('tokens')
            ->get()
            ->map(fn ($r) => [
                'model' => $r->model,
                'tokens' => (int) $r->tokens,
                'cost_usd' => round((float) $r->cost, 4),
                'calls' => (int) $r->calls,
            ])
            ->values()
            ->all();

        // ---- kind breakdown (chat / vision / summary / memory) ----
        $byKind = (clone $usageQuery)
            ->selectRaw("kind, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(estimated_cost_usd),0) as cost, COUNT(*) as calls")
            ->groupBy('kind')
            ->orderByDesc('tokens')
            ->get()
            ->map(fn ($r) => [
                'kind' => $r->kind,
                'tokens' => (int) $r->tokens,
                'cost_usd' => round((float) $r->cost, 4),
                'calls' => (int) $r->calls,
            ])
            ->values()
            ->all();

        // ---- top conversations by token spend ----
        $topConvRows = (clone $usageQuery)
            ->selectRaw('conversation_id, COALESCE(SUM(total_tokens),0) as tokens, COALESCE(SUM(estimated_cost_usd),0) as cost, COUNT(*) as calls')
            ->whereNotNull('conversation_id')
            ->groupBy('conversation_id')
            ->orderByDesc('tokens')
            ->limit(10)
            ->get();

        $convIds = $topConvRows->pluck('conversation_id')->filter()->values();
        $convMap = $convIds->isEmpty()
            ? collect()
            : Conversation::whereIn('id', $convIds)->get()->keyBy('id');
        $msgCounts = $convIds->isEmpty()
            ? []
            : Message::whereIn('conversation_id', $convIds)
                ->selectRaw('conversation_id, COUNT(*) as c')
                ->groupBy('conversation_id')
                ->pluck('c', 'conversation_id')
                ->all();

        $topConversations = $topConvRows->map(function ($r) use ($convMap, $msgCounts) {
            $conv = $convMap[$r->conversation_id] ?? null;
            return [
                'conversation_id' => $r->conversation_id,
                'psid' => $conv?->psid ? mb_substr($conv->psid, 0, 6).'…' : null,
                'channel' => $conv->channel ?? null,
                'messages' => (int) ($msgCounts[$r->conversation_id] ?? 0),
                'tokens' => (int) $r->tokens,
                'cost_usd' => round((float) $r->cost, 4),
                'calls' => (int) $r->calls,
            ];
        })->all();

        return [
            'range_days' => $days,
            'since' => $since->toDateString(),
            'totals' => [
                'prompt_tokens' => (int) ($totals->prompt_tokens ?? 0),
                'completion_tokens' => (int) ($totals->completion_tokens ?? 0),
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => round($costUsd, 4),
                'ai_calls' => (int) ($totals->calls ?? 0),
                'conversations' => $conversations,
                'conversations_with_ai' => $usageConversations,
                'messages_in' => $messagesIn,
                'messages_out' => $messagesOut,
                'messages' => $messages,
                'cost_per_conversation_usd' => $conversations > 0 ? round($costUsd / $conversations, 4) : 0,
                'tokens_per_conversation' => $conversations > 0 ? round($totalTokens / $conversations) : 0,
                'cost_per_message_usd' => $messages > 0 ? round($costUsd / $messages, 4) : 0,
            ],
            'per_day' => $perDay,
            'by_model' => $byModel,
            'by_kind' => $byKind,
            'top_conversations' => $topConversations,
        ];
    }
}