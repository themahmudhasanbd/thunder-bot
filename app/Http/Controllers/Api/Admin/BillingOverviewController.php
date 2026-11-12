<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Platform billing health: MRR, plan distribution, trials, overdue AR,
 * expiring subscriptions, 12-month revenue.
 */
class BillingOverviewController extends Controller
{
    public function index(Request $request)
    {
        // MRR: active (non-trial) current subscriptions' monthly price.
        $mrr = (float) Subscription::where('status', 'active')
            ->whereNull('superseded_at')
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->sum('plans.price_monthly');

        $distribution = Plan::orderBy('sort_order')
            ->get()
            ->map(fn (Plan $p) => [
                'plan_id' => $p->id,
                'plan_name' => $p->name,
                'count' => Subscription::where('plan_id', $p->id)
                    ->where('status', 'active')
                    ->whereNull('superseded_at')
                    ->count(),
            ])->values();

        $trialsInFlight = Subscription::where('status', 'trial')
            ->whereNull('superseded_at')
            ->count();

        $overdue = Invoice::with('workspace:id,name')
            ->where('status', 'issued')
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->orderBy('due_at')
            ->limit(50)
            ->get()
            ->map(fn (Invoice $i) => [
                'id' => $i->id,
                'number' => $i->number,
                'workspace_name' => $i->workspace?->name,
                'amount' => $i->amount,
                'days_overdue' => $i->daysOverdue(),
            ])->values();

        $expiringSoon = Subscription::with(['workspace:id,name', 'plan:id,name'])
            ->where('status', 'active')
            ->whereNull('superseded_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', now())
            ->where('ends_at', '<=', now()->addDays(7))
            ->orderBy('ends_at')
            ->limit(50)
            ->get()
            ->map(fn (Subscription $s) => [
                'workspace_name' => $s->workspace?->name,
                'plan_name' => $s->plan?->name,
                'ends_at' => $s->ends_at?->toDateTimeString(),
            ])->values();

        $revenue12mo = [];
        for ($i = 11; $i >= 0; $i--) {
            $month = now()->subMonths($i);
            $total = (float) Invoice::where('status', 'paid')
                ->whereYear('paid_at', $month->year)
                ->whereMonth('paid_at', $month->month)
                ->sum('amount');
            $revenue12mo[] = ['month' => $month->format('Y-m'), 'total' => $total];
        }

        return response()->json([
            'mrr' => $mrr,
            'plan_distribution' => $distribution,
            'trials_in_flight' => $trialsInFlight,
            'overdue_invoices' => $overdue,
            'expiring_soon' => $expiringSoon,
            'revenue_12mo' => $revenue12mo,
        ]);
    }
}
