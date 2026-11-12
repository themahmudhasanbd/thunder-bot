<?php

namespace App\Services\ThunderBot;

use App\Models\Conversation;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Workspace-scoped list/detail queries shared by the client REST
 * controllers and the MCP tool registry. Single source of truth:
 * the MCP tool and the dashboard button are incapable of disagreeing.
 *
 * $filters keys: status, search, channel, active_only, page, per_page.
 */
class PortalQueryService
{
    // ------------------------------------------------------------------
    // Orders
    // ------------------------------------------------------------------

    public static function orders(string $workspaceId, array $filters = []): LengthAwarePaginator
    {
        $query = Order::where('workspace_id', $workspaceId)->latest('created_at');

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['search'])) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $filters['search']).'%';
            $query->where(function ($q) use ($like) {
                $q->where('order_number', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like);
            });
        }

        return $query->paginate(
            self::perPage($filters, 25), ['*'], 'page', $filters['page'] ?? null
        );
    }

    public static function order(string $workspaceId, string $id): ?Order
    {
        return Order::where('workspace_id', $workspaceId)->find($id);
    }

    // ------------------------------------------------------------------
    // Conversations
    // ------------------------------------------------------------------

    public static function conversations(string $workspaceId, array $filters = []): LengthAwarePaginator
    {
        $query = Conversation::query()
            ->whereHas('page', fn ($q) => $q->where('workspace_id', $workspaceId))
            ->with(['page', 'messages' => fn ($q) => $q->latest()->limit(1)]);

        if (in_array($filters['channel'] ?? null, ['messenger', 'instagram'], true)) {
            $query->where('channel', $filters['channel']);
        }

        // ?status=open|closed — open = bot is handling, closed = handed off to a human.
        if (in_array($filters['status'] ?? null, ['open', 'closed'], true)) {
            $query->where('status', $filters['status'] === 'open' ? 'bot' : 'human');
        }

        // ?search= matches the PSID or any message text in the thread.
        if (!empty($filters['search'])) {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $filters['search']).'%';
            $query->where(function ($q) use ($like) {
                $q->where('psid', 'like', $like)
                    ->orWhereHas('messages', fn ($mq) => $mq->where('body', 'like', $like));
            });
        }

        return $query->latest('last_message_at')->paginate(
            self::perPage($filters, 25), ['*'], 'page', $filters['page'] ?? null
        );
    }

    public static function conversation(string $workspaceId, string $id): ?Conversation
    {
        return Conversation::query()
            ->whereHas('page', fn ($q) => $q->where('workspace_id', $workspaceId))
            ->with(['page', 'messages' => fn ($q) => $q->oldest()])
            ->find($id);
    }

    // ------------------------------------------------------------------
    // Invoices / coupons
    // ------------------------------------------------------------------

    public static function invoices(string $workspaceId, array $filters = []): LengthAwarePaginator
    {
        return Invoice::with('plan:id,name')
            ->where('workspace_id', $workspaceId)
            ->orderByDesc('issued_at')
            ->paginate(self::perPage($filters, 25), ['*'], 'page', $filters['page'] ?? null);
    }

    public static function coupons(string $workspaceId, bool $activeOnly, array $filters = []): LengthAwarePaginator
    {
        $query = Coupon::where('workspace_id', $workspaceId)->orderByDesc('created_at');

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->paginate(self::perPage($filters, 50), ['*'], 'page', $filters['page'] ?? null);
    }

    // ------------------------------------------------------------------
    // Billing snapshot (extracted from Client BillingController::show)
    // ------------------------------------------------------------------

    public static function billingSnapshot(User $user, PlanLimitService $limits): array
    {
        $workspace = $user->workspace;
        $snapshot = $limits->snapshot($workspace);
        $plan = $snapshot['plan'];
        $subscription = $snapshot['subscription'];

        $overdueInvoices = Invoice::where('workspace_id', $workspace->id)
            ->where('status', 'issued')
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->orderBy('due_at')
            ->get()
            ->map(fn (Invoice $i) => [
                'number' => $i->number,
                'amount' => $i->amount,
                'due_at' => $i->due_at?->toDateTimeString(),
            ])->values();

        $history = Subscription::with('plan:id,name')
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (Subscription $s) => [
                'plan_name' => $s->plan?->name,
                'status' => $s->status,
                'starts_at' => $s->starts_at?->toDateTimeString(),
                'ends_at' => $s->ends_at?->toDateTimeString(),
            ])->values();

        return [
            'plan' => $plan ? [
                'id' => $plan->id,
                'name' => $plan->name,
                'slug' => $plan->slug,
                'price_monthly' => $plan->price_monthly,
                'currency' => $plan->currency,
                'limits' => $plan->limits ?? [],
            ] : null,
            'subscription' => $subscription ? [
                'status' => $subscription->status,
                'starts_at' => $subscription->starts_at?->toDateTimeString(),
                'ends_at' => $subscription->ends_at?->toDateTimeString(),
                'trial_ends_at' => $subscription->trial_ends_at?->toDateTimeString(),
            ] : null,
            'usage' => $snapshot['usage'],
            'over_limit' => $snapshot['over_limit'],
            'warn_at_pct' => PlanLimitService::WARN_AT_PCT,
            'uddoktapay_enabled' => app(UddoktaPayService::class)->isConfigured(),
            'has_overdue' => $overdueInvoices->isNotEmpty(),
            'overdue_invoices' => $overdueInvoices,
            'subscription_history' => $history,
        ];
    }

    // ------------------------------------------------------------------
    // Row formatters — shared by REST controllers and the MCP registry.
    // ------------------------------------------------------------------

    public static function conversationListRow($c): array
    {
        $last = $c->messages->first();

        return [
            'id' => $c->id,
            'psid' => $c->psid,
            'channel' => $c->channel ?? 'messenger',
            'status' => $c->status,
            'opted_out' => (bool) $c->opted_out,
            'page' => ['id' => $c->page->id, 'name' => $c->page->name],
            'last_message' => $last ? [
                'direction' => $last->direction,
                'body' => $last->body,
                'created_at' => $last->created_at?->toDateTimeString(),
            ] : null,
            'last_message_at' => $c->last_message_at?->toDateTimeString(),
        ];
    }

    public static function conversationDetailRow($c): array
    {
        return [
            'id' => $c->id,
            'psid' => $c->psid,
            'status' => $c->status,
            'opted_out' => (bool) $c->opted_out,
            'referral_ref' => $c->referral_ref,
            'referral_source' => $c->referral_source,
            'page' => ['id' => $c->page->id, 'name' => $c->page->name],
            'customer_profile' => $c->customer_profile,
            'messages' => $c->messages->map(fn ($m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'sender' => $m->sender,
                'body' => $m->body,
                'image_url' => $m->payload['image_url'] ?? null,
                'created_at' => $m->created_at?->toDateTimeString(),
            ])->values()->all(),
        ];
    }

    public static function invoiceRow($i): array
    {
        return [
            'id' => $i->id,
            'number' => $i->number,
            'plan' => $i->plan ? ['id' => $i->plan->id, 'name' => $i->plan->name] : null,
            'period_start' => $i->period_start?->toDateTimeString(),
            'period_end' => $i->period_end?->toDateTimeString(),
            'amount' => $i->amount,
            'currency' => $i->currency,
            'status' => $i->status,
            'due_at' => $i->due_at?->toDateTimeString(),
            'issued_at' => $i->issued_at?->toDateTimeString(),
            'paid_at' => $i->paid_at?->toDateTimeString(),
        ];
    }

    public static function couponRow($c): array
    {
        return [
            'id' => $c->id,
            'code' => $c->code,
            'type' => $c->type,
            'value' => $c->value,
            'min_order_amount' => $c->min_order_amount,
            'max_uses' => $c->max_uses,
            'used_count' => $c->used_count,
            'is_active' => (bool) $c->is_active,
            'starts_at' => $c->starts_at?->toDateTimeString(),
            'ends_at' => $c->ends_at?->toDateTimeString(),
        ];
    }

    // ------------------------------------------------------------------

    protected static function perPage(array $filters, int $default): int
    {
        return max(1, min(100, (int) ($filters['per_page'] ?? $default)));
    }
}
