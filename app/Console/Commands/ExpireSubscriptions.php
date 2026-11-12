<?php

namespace App\Console\Commands;

use App\Models\BillingAuditLog;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\ThunderBot\PaymentReminder;
use App\Notifications\ThunderBot\SubscriptionExpiring;
use App\Notifications\ThunderBot\TrialEnding;
use App\Services\ThunderBot\BillingService;
use Illuminate\Console\Command;

/**
 * Nightly billing maintenance:
 *  - trial rows past trial_ends_at → expired
 *  - active rows past ends_at → cancelled (if cancel_at_period_end) else expired
 *  - future-dated plan changes take effect (supersede the old row)
 *  - trial ending in 3 days → TrialEnding notification
 *  - subscription expiring in 7/3/1 days → SubscriptionExpiring notification
 *  - manual dunning ladder: invoice due +7/+14/+30d reminders,
 *    +30d unpaid → subscription past_due, +45d unpaid → expired
 *
 * Notify-once guards are enforced via billing_audit_logs so the job can
 * run daily without spamming.
 */
class ExpireSubscriptions extends Command
{
    protected $signature = 'billing:expire-subscriptions {--dry-run : Report what would change without writing anything}';

    protected $description = 'Expire subscriptions, run the dunning ladder, and send billing reminders';

    public function __construct(protected BillingService $billing)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $counts = ['expired' => 0, 'cancelled' => 0, 'past_due' => 0, 'reminders' => 0, 'superseded' => 0];

        // ---- 1. Trial expiry -------------------------------------------------
        $trials = Subscription::where('status', 'trial')
            ->whereNull('superseded_at')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<', now())
            ->get();

        foreach ($trials as $sub) {
            $this->transition($sub, 'expired', 'trial_expired', $dry);
            $counts['expired']++;
        }

        // ---- 2. Active expiry / end-of-cycle cancellation ---------------------
        $actives = Subscription::where('status', 'active')
            ->whereNull('superseded_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<', now())
            ->get();

        foreach ($actives as $sub) {
            if ($sub->cancel_at_period_end) {
                $this->transition($sub, 'cancelled', 'subscription_cancelled_cycle_end', $dry);
                $counts['cancelled']++;
            } else {
                $this->transition($sub, 'expired', 'subscription_expired', $dry);
                $counts['expired']++;
            }
        }

        // ---- 3. Future-dated plan changes take effect -------------------------
        // The "current" row per workspace is the started, non-superseded row
        // with the latest starts_at (e.g. a downgrade scheduled for the
        // cycle end). Every other started row is closed out. The sort is
        // fully deterministic so same-second created_at ties can't flip it.
        $started = Subscription::whereNull('superseded_at')
            ->where(function ($q) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->get()
            ->groupBy('workspace_id');

        foreach ($started as $rows) {
            $current = $rows->sort(function (Subscription $a, Subscription $b) {
                $cmp = $b->starts_at <=> $a->starts_at; // null starts_at = oldest
                if ($cmp !== 0) {
                    return $cmp;
                }
                $activeA = in_array($a->status, ['trial', 'active'], true) ? 1 : 0;
                $activeB = in_array($b->status, ['trial', 'active'], true) ? 1 : 0;
                $cmp = $activeB <=> $activeA;
                if ($cmp !== 0) {
                    return $cmp;
                }
                $cmp = $b->created_at <=> $a->created_at;
                if ($cmp !== 0) {
                    return $cmp;
                }

                return strcmp($b->id, $a->id);
            })->first();

            foreach ($rows as $old) {
                if ($old->id === $current->id) {
                    continue;
                }
                if (!$dry) {
                    $old->update(['superseded_at' => now()]);
                    BillingAuditLog::log($old->workspace_id, 'subscription_superseded', [
                        'subscription_id' => $old->id,
                    ], ['superseded_at' => now()->toDateTimeString()], null, 'system');
                }
                $counts['superseded']++;
            }
        }

        // ---- 4. Trial-ending + expiry warnings --------------------------------
        foreach (Subscription::where('status', 'trial')->whereNull('superseded_at')
            ->whereNotNull('trial_ends_at')->get() as $sub) {
            $days = (int) round(now()->diffInDays($sub->trial_ends_at, false));
            if ($days === 3 && !$this->alreadyNotified($sub->workspace_id, 'trial_ending_notified', $sub->id)) {
                $this->notifyWorkspace($sub->workspace_id, new TrialEnding($sub->load('plan'), 3), $dry);
                $this->markNotified($sub->workspace_id, 'trial_ending_notified', $sub->id, $dry);
                $counts['reminders']++;
            }
        }

        foreach (Subscription::where('status', 'active')->whereNull('superseded_at')
            ->whereNotNull('ends_at')->get() as $sub) {
            $days = (int) round(now()->diffInDays($sub->ends_at, false));
            if (in_array($days, [7, 3, 1], true)
                && !$this->alreadyNotified($sub->workspace_id, "expiry_warning_{$days}d", $sub->id)) {
                $this->notifyWorkspace($sub->workspace_id, new SubscriptionExpiring($sub->load('plan'), $days), $dry);
                $this->markNotified($sub->workspace_id, "expiry_warning_{$days}d", $sub->id, $dry);
                $counts['reminders']++;
            }
        }

        // ---- 5. Dunning ladder -------------------------------------------------
        foreach (Invoice::where('status', 'issued')->whereNotNull('due_at')
            ->where('due_at', '<', now())->with(['workspace', 'plan'])->get() as $invoice) {
            $overdue = $invoice->daysOverdue();

            if ($overdue >= 45) {
                // Final: expire the workspace's current subscription.
                $sub = $invoice->workspace->subscription;
                if ($sub && in_array($sub->status, ['active', 'past_due'], true)) {
                    $this->transition($sub, 'expired', 'subscription_expired_unpaid', $dry, [
                        'invoice_number' => $invoice->number,
                    ]);
                    $counts['expired']++;
                }
                if (!$this->alreadyNotified($invoice->workspace_id, 'dunning_final', $invoice->id)) {
                    $this->notifyWorkspace($invoice->workspace_id, new PaymentReminder($invoice, $overdue, 3), $dry);
                    $this->markNotified($invoice->workspace_id, 'dunning_final', $invoice->id, $dry);
                    $counts['reminders']++;
                }
                continue;
            }

            $stage = $overdue >= 30 ? 3 : ($overdue >= 14 ? 2 : ($overdue >= 7 ? 1 : 0));

            if ($stage === 0) {
                continue;
            }

            if ($stage === 3) {
                $sub = $invoice->workspace->subscription;
                if ($sub && $sub->status === 'active') {
                    $this->transition($sub, 'past_due', 'subscription_past_due', $dry, [
                        'invoice_number' => $invoice->number,
                    ]);
                    $counts['past_due']++;
                }
            }

            if ($invoice->reminder_stage < $stage
                && !$this->alreadyNotified($invoice->workspace_id, "dunning_stage_{$stage}", $invoice->id)) {
                if (!$dry) {
                    $invoice->update(['reminder_stage' => $stage]);
                }
                $this->notifyWorkspace($invoice->workspace_id, new PaymentReminder($invoice, $overdue, $stage), $dry);
                $this->markNotified($invoice->workspace_id, "dunning_stage_{$stage}", $invoice->id, $dry);
                $counts['reminders']++;
            }
        }

        $this->info(($dry ? '[DRY RUN] ' : '').json_encode($counts));

        return self::SUCCESS;
    }

    // ------------------------------------------------------------------

    protected function transition(Subscription $sub, string $to, string $action, bool $dry, array $extra = []): void
    {
        if ($dry) {
            return;
        }

        $before = ['status' => $sub->status];
        $sub->update(['status' => $to]);
        BillingAuditLog::log($sub->workspace_id, $action, $before, array_merge([
            'status' => $to,
            'subscription_id' => $sub->id,
        ], $extra), null, 'system');
    }

    protected function alreadyNotified(string $workspaceId, string $action, string $refId): bool
    {
        return BillingAuditLog::where('workspace_id', $workspaceId)
            ->where('action', $action)
            ->where('created_at', '>=', now()->subDays(60))
            ->where('after->ref_id', $refId)
            ->exists();
    }

    protected function markNotified(string $workspaceId, string $action, string $refId, bool $dry): void
    {
        if ($dry) {
            return;
        }

        BillingAuditLog::log($workspaceId, $action, null, ['ref_id' => $refId], null, 'system');
    }

    protected function notifyWorkspace(string $workspaceId, $notification, bool $dry): void
    {
        if ($dry) {
            return;
        }

        $users = User::where('workspace_id', $workspaceId)
            ->where('role', 'client')
            ->where('is_active', true)
            ->get();

        foreach ($users as $user) {
            try {
                $user->notify($notification);
            } catch (\Throwable) {
                // Never fail the nightly job on a notification error.
            }
        }
    }
}
