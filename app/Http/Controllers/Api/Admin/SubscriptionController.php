<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesIndex;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Workspace;
use App\Services\ThunderBot\BillingService;
use App\Services\ThunderBot\PlanLimitService;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    use PaginatesIndex;

    public function __construct(
        protected PlanLimitService $limits,
        protected BillingService $billing,
    ) {}

    protected function planShape(?Plan $plan): ?array
    {
        if (! $plan) {
            return null;
        }

        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'price_monthly' => $plan->price_monthly,
            'currency' => $plan->currency,
            'limits' => $plan->limits ?? [],
            'is_active' => $plan->is_active,
        ];
    }

    protected function subscriptionShape(?Subscription $subscription): ?array
    {
        if (!$subscription) {
            return null;
        }

        return [
            'id' => $subscription->id,
            'plan_id' => $subscription->plan_id,
            'status' => $subscription->status,
            'starts_at' => $subscription->starts_at?->toDateTimeString(),
            'ends_at' => $subscription->ends_at?->toDateTimeString(),
            'trial_ends_at' => $subscription->trial_ends_at?->toDateTimeString(),
            'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end,
            'cancel_reason' => $subscription->cancel_reason,
            'superseded_at' => $subscription->superseded_at?->toDateTimeString(),
            'notes' => $subscription->notes,
            'created_at' => $subscription->created_at?->toDateTimeString(),
        ];
    }

    protected function usageShape(Workspace $workspace): array
    {
        $snapshot = $this->limits->snapshot($workspace);

        return [
            'plan' => $this->planShape($snapshot['plan']),
            'subscription' => $this->subscriptionShape($snapshot['subscription']),
            'usage' => $snapshot['usage'],
            'over_limit' => $snapshot['over_limit'],
        ];
    }

    /**
     * All subscriptions, filterable by status.
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', Subscription::STATUSES)],
        ]);

        $query = Subscription::with(['workspace:id,name', 'plan:id,name,slug'])
            ->orderByDesc('created_at');

        if (!empty($data['status'])) {
            $query->where('status', $data['status']);
        }

        $page = $query->paginate($this->perPage($request));

        return response()->json([
            'subscriptions' => $page->getCollection()->map(fn (Subscription $s) => [
                'id' => $s->id,
                'workspace' => $s->workspace ? ['id' => $s->workspace->id, 'name' => $s->workspace->name] : null,
                'plan' => $s->plan ? ['id' => $s->plan->id, 'name' => $s->plan->name] : null,
                'status' => $s->status,
                'starts_at' => $s->starts_at?->toDateTimeString(),
                'ends_at' => $s->ends_at?->toDateTimeString(),
                'trial_ends_at' => $s->trial_ends_at?->toDateTimeString(),
                'created_at' => $s->created_at?->toDateTimeString(),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Manually activate/change a workspace's subscription (offline payment
     * flow: the merchant pays via bKash, the admin activates here).
     *
     * Creates a new subscription record; the previous current rows are
     * marked superseded (history is preserved, never deleted). For paid
     * plans an invoice is auto-issued.
     */
    public function upsert(Request $request, Workspace $workspace)
    {
        $data = $request->validate([
            'plan_id' => ['required', 'uuid', 'exists:plans,id'],
            'status' => ['required', 'string', 'in:'.implode(',', Subscription::STATUSES)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'trial_ends_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $result = $this->billing->assignSubscription($workspace, $data, $request->user());
        $subscription = $result['subscription'];

        return response()->json([
            'subscription' => $this->subscriptionShape($subscription),
            'plan' => $this->planShape($subscription->plan),
            'invoice' => $result['invoice'] ? [
                'id' => $result['invoice']->id,
                'number' => $result['invoice']->number,
                'amount' => $result['invoice']->amount,
                'due_at' => $result['invoice']->due_at?->toDateTimeString(),
            ] : null,
        ], 201);
    }

    /**
     * Cancel a subscription: end_of_cycle keeps access until ends_at
     * (the nightly job flips it to cancelled); immediate cancels now.
     */
    public function cancel(Request $request, Workspace $workspace)
    {
        $data = $request->validate([
            'mode' => ['required', 'string', 'in:end_of_cycle,immediate'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $subscription = $workspace->subscription;

        if (!$subscription) {
            return response()->json(['message' => 'Workspace has no active subscription.'], 422);
        }

        $subscription = $this->billing->cancelSubscription(
            $subscription, $data['mode'], $data['reason'] ?? null, $request->user(),
        );

        return response()->json([
            'subscription' => $this->subscriptionShape($subscription),
        ]);
    }

    /**
     * Change plan with upgrade/downgrade policy (adjustment invoices,
     * next-cycle downgrades).
     */
    public function changePlan(Request $request, Workspace $workspace)
    {
        $data = $request->validate([
            'plan_id' => ['required', 'uuid', 'exists:plans,id'],
        ]);

        $result = $this->billing->changePlan(
            $workspace, Plan::findOrFail($data['plan_id']), $request->user(),
        );

        return response()->json([
            'subscription' => $this->subscriptionShape($result['subscription']),
            'plan' => $this->planShape($result['subscription']->plan),
            'direction' => $result['direction'],
            'invoice' => $result['invoice'] ? [
                'id' => $result['invoice']->id,
                'number' => $result['invoice']->number,
                'amount' => $result['invoice']->amount,
            ] : null,
        ]);
    }

    /**
     * Plan + subscription + metered usage for one workspace.
     */
    public function usage(Workspace $workspace)
    {
        return response()->json($this->usageShape($workspace));
    }
}
