<?php

namespace App\Services\ThunderBot;

use App\Models\AiUsageLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Plan;
use App\Models\Workspace;

/**
 * Plan limits + usage metering for the billing system.
 *
 * Effective plan resolution: the workspace's latest subscription plan when
 * present, otherwise the Free plan (so existing workspaces keep working
 * without manual admin action). A null limit means unlimited.
 */
class PlanLimitService
{
    /**
     * Usage percent at which the dashboard shows an amber "approaching
     * limit" warning (P0-7).
     */
    public const WARN_AT_PCT = 80;

    public const METRICS = [
        'messages_per_month' => ['label' => 'AI messages / month', 'unit' => 'messages'],
        'conversations_per_month' => ['label' => 'Conversations / month', 'unit' => 'conversations'],
        'ai_tokens_per_month' => ['label' => 'AI tokens / month', 'unit' => 'tokens'],
        'max_products' => ['label' => 'Products', 'unit' => 'products'],
        'max_pages' => ['label' => 'Facebook Pages', 'unit' => 'pages'],
    ];

    /**
     * The plan whose limits apply to this workspace, or null when no plan
     * can be resolved (e.g. plans table not seeded yet). Null means
     * unlimited — billing must never break the product.
     */
    public function effectivePlan(Workspace $workspace): ?Plan
    {
        $plan = $workspace->subscription?->plan;

        return $plan ?? Plan::where('slug', 'free')->first();
    }

    /**
     * @return array{used:int, limit:int|null}
     */
    public function usage(Workspace $workspace, string $metric): array
    {
        $limit = $this->effectivePlan($workspace)?->limit($metric);

        $used = match ($metric) {
            'messages_per_month' => $this->messagesThisMonth($workspace),
            'conversations_per_month' => $this->conversationsThisMonth($workspace),
            'ai_tokens_per_month' => $this->tokensThisMonth($workspace),
            'max_products' => $this->productCount($workspace),
            'max_pages' => $this->pageCount($workspace),
            default => 0,
        };

        return ['used' => $used, 'limit' => $limit];
    }

    /**
     * @return array{allowed:bool, used:int, limit:int|null}
     */
    public function check(Workspace $workspace, string $metric): array
    {
        $usage = $this->usage($workspace, $metric);
        $allowed = $usage['limit'] === null || $usage['used'] < $usage['limit'];

        return ['allowed' => $allowed, 'used' => $usage['used'], 'limit' => $usage['limit']];
    }

    /**
     * Whether the workspace may currently receive AI replies: an active
     * subscription period (or none → Free limits) AND within the
     * message/token quotas. Never throws — fails open with a logged
     * warning so a billing hiccup can't silently kill the bot.
     */
    public function aiAllowed(Workspace $workspace): bool
    {
        try {
            $subscription = $workspace->subscription;

            if ($subscription && !$subscription->isActivePeriod()) {
                return false;
            }

            foreach (['messages_per_month', 'ai_tokens_per_month'] as $metric) {
                if (!$this->check($workspace, $metric)['allowed']) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('thunderbot.plan.check_failed', [
                'workspace_id' => $workspace->id,
                'error' => $e->getMessage(),
            ]);

            return true;
        }
    }

    /**
     * Full usage snapshot for dashboards.
     *
     * Each usage row carries pct (null when unlimited), warning (>=80%)
     * and critical (>=100%) flags so the dashboard can render amber/red
     * banners without extra requests.
     *
     * @return array{plan:?Plan, subscription:?Subscription, usage:array, over_limit:bool, warn_at_pct:int}
     */
    public function snapshot(Workspace $workspace): array
    {
        $plan = $this->effectivePlan($workspace);
        $usage = [];
        $overLimit = false;

        foreach (self::METRICS as $metric => $meta) {
            $row = $this->usage($workspace, $metric);
            $exceeded = $row['limit'] !== null && $row['used'] >= $row['limit'];
            $overLimit = $overLimit || $exceeded;
            $pct = ($row['limit'] !== null && $row['limit'] > 0)
                ? (int) round($row['used'] / $row['limit'] * 100)
                : null;
            $usage[] = [
                'metric' => $metric,
                'label' => $meta['label'],
                'unit' => $meta['unit'],
                'used' => $row['used'],
                'limit' => $row['limit'],
                'pct' => $pct,
                'warning' => $pct !== null && $pct >= self::WARN_AT_PCT && !$exceeded,
                'critical' => $exceeded,
            ];
        }

        return [
            'plan' => $plan,
            'subscription' => $workspace->subscription,
            'usage' => $usage,
            'over_limit' => $overLimit,
            'warn_at_pct' => self::WARN_AT_PCT,
        ];
    }

    // ------------------------------------------------------------------
    // Meters
    // ------------------------------------------------------------------

    protected function messagesThisMonth(Workspace $workspace): int
    {
        return Message::where('direction', 'out')
            ->whereHas('conversation.page', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }

    protected function conversationsThisMonth(Workspace $workspace): int
    {
        return Conversation::whereHas('page', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();
    }

    protected function tokensThisMonth(Workspace $workspace): int
    {
        return (int) AiUsageLog::where('workspace_id', $workspace->id)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('total_tokens');
    }

    protected function productCount(Workspace $workspace): int
    {
        $total = 0;
        foreach ($workspace->productSources as $source) {
            $catalog = $source->config['catalog'] ?? [];
            $total += is_array($catalog) ? count($catalog) : 0;
        }

        return $total;
    }

    protected function pageCount(Workspace $workspace): int
    {
        return $workspace->pages()->count();
    }
}
