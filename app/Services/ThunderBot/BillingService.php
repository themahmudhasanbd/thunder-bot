<?php

namespace App\Services\ThunderBot;

use App\Exceptions\ThunderBot\DuplicateTrxIdException;
use App\Models\BillingAuditLog;
use App\Models\Invoice;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Receipt;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ThunderBot\InvoiceIssued;
use App\Notifications\ThunderBot\PaymentRejected;
use App\Notifications\ThunderBot\PaymentVerified;
use App\Notifications\ThunderBot\PlanChanged;
use Illuminate\Support\Facades\DB;

/**
 * Manual/offline billing engine for Thunder Bot.
 *
 * Money flow (no gateway): merchant pays via bKash/Nagad/Rocket "send money"
 * to a Thunder Nexus number → submits a payment claim (TrxID) → admin
 * verifies → receipt issued + subscription activated/extended.
 *
 * Invoice numbers: INV-2026-0001, sequential per calendar year, allocated
 * inside a transaction (MAX+1). Adjustment invoices: INV-2026-0001-ADJ.
 * Receipt numbers: REC-2026-0001.
 */
class BillingService
{
    // ------------------------------------------------------------------
    // Invoices
    // ------------------------------------------------------------------

    public function nextInvoiceNumber(?string $suffix = null): string
    {
        $year = now()->year;
        $prefix = "INV-{$year}-";

        $latest = Invoice::where('number', 'like', $prefix.'%')
            ->orderByDesc('number')
            ->lockForUpdate()
            ->first();
        $max = $latest?->number;

        $seq = 1;
        if ($max && preg_match('/-(\d{4})(-ADJ)?$/', $max, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        $number = $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);

        return $suffix ? $number.'-'.$suffix : $number;
    }

    public function nextReceiptNumber(): string
    {
        $year = now()->year;
        $prefix = "REC-{$year}-";

        $latest = Receipt::where('number', 'like', $prefix.'%')
            ->orderByDesc('number')
            ->lockForUpdate()
            ->first();
        $max = $latest?->number;

        $seq = 1;
        if ($max && preg_match('/-(\d{4})$/', $max, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Issue an invoice for a workspace + plan + period.
     */
    public function issueInvoice(
        Workspace $workspace,
        Plan $plan,
        ?\DateTimeInterface $periodStart = null,
        ?\DateTimeInterface $periodEnd = null,
        ?float $amount = null,
        int $dueInDays = 3,
        ?Subscription $subscription = null,
        ?User $actor = null,
        ?string $suffix = null,
    ): Invoice {
        return DB::transaction(function () use ($workspace, $plan, $periodStart, $periodEnd, $amount, $dueInDays, $subscription, $actor, $suffix) {
            $invoice = Invoice::create([
                'number' => $this->nextInvoiceNumber($suffix),
                'workspace_id' => $workspace->id,
                'subscription_id' => $subscription?->id,
                'plan_id' => $plan->id,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'amount' => $amount ?? (float) $plan->price_monthly,
                'currency' => $plan->currency ?? 'BDT',
                'status' => 'issued',
                'due_at' => now()->addDays($dueInDays),
                'issued_at' => now(),
            ]);

            BillingAuditLog::log($workspace->id, 'invoice_issued', null, [
                'invoice_id' => $invoice->id,
                'number' => $invoice->number,
                'plan' => $plan->name,
                'amount' => (float) $invoice->amount,
            ], $actor?->id, $actor ? 'admin' : 'system');

            $this->notifyClients($workspace, new InvoiceIssued($invoice->load('plan')));

            return $invoice;
        });
    }

    public function voidInvoice(Invoice $invoice, User $admin, string $reason): Invoice
    {
        if ($invoice->status === 'paid') {
            throw new \LogicException('A paid invoice cannot be voided.');
        }

        $before = ['status' => $invoice->status];
        $invoice->update(['status' => 'void']);

        BillingAuditLog::log($invoice->workspace_id, 'invoice_voided', $before, [
            'status' => 'void',
            'reason' => $reason,
            'invoice_id' => $invoice->id,
            'number' => $invoice->number,
        ], $admin->id);

        return $invoice->fresh();
    }

    // ------------------------------------------------------------------
    // Payment claims ("I paid")
    // ------------------------------------------------------------------

    /**
     * Record a client's payment claim. Guards against duplicate TrxIDs
     * across ALL workspaces — a reused TrxID is a fraud signal.
     *
     * @throws DuplicateTrxIdException
     */
    public function recordClaim(
        Workspace $workspace,
        string $invoiceId,
        string $method,
        string $trxId,
        ?string $senderMsisdn,
        float $amount,
    ): SubscriptionPayment {
        $trxId = strtoupper(trim($trxId));

        if (SubscriptionPayment::where('trx_id', $trxId)->exists()) {
            throw new DuplicateTrxIdException($trxId);
        }

        $invoice = Invoice::where('workspace_id', $workspace->id)->findOrFail($invoiceId);

        if (!$invoice->isOpen()) {
            throw new \LogicException("Invoice {$invoice->number} is {$invoice->status} and cannot receive claims.");
        }

        $payment = SubscriptionPayment::create([
            'workspace_id' => $workspace->id,
            'subscription_id' => $invoice->subscription_id,
            'invoice_id' => $invoice->id,
            'method' => $method,
            'trx_id' => $trxId,
            'sender_msisdn' => $senderMsisdn,
            'amount' => $amount,
            'paid_at' => now(),
            'status' => 'pending',
        ]);

        BillingAuditLog::log($workspace->id, 'payment_claimed', null, [
            'payment_id' => $payment->id,
            'invoice_number' => $invoice->number,
            'trx_id' => $trxId,
            'method' => $method,
            'amount' => $amount,
        ], null, 'system');

        return $payment;
    }

    /**
     * Verify a payment claim: marks the invoice paid, issues a receipt,
     * and activates/extends the subscription — atomically.
     *
     * @return array{payment: SubscriptionPayment, receipt: Receipt, subscription: Subscription}
     */
    public function verifyPayment(SubscriptionPayment $payment, User $admin): array
    {
        if (!$payment->isPending()) {
            throw new \LogicException("Payment {$payment->trx_id} is already {$payment->status}.");
        }

        return $this->fulfillVerifiedPayment($payment, $admin);
    }

    /**
     * Record an online (UddoktaPay) payment and fulfil it atomically.
     *
     * Unlike manual claims there is no admin verifier: the payment row is
     * created already-verified and the shared fulfillment core marks the
     * invoice paid, issues the receipt and activates/extends the
     * subscription — all in one transaction.
     *
     * Idempotent: an already-paid invoice or a duplicate gateway
     * transaction returns ['already_paid' => true] with no side effects,
     * so double webhook delivery yields exactly one receipt.
     *
     * @param  array{transaction_id: string, payment_method?: ?string, sender_number?: ?string, amount?: mixed, uddoktapay_invoice_id?: ?string}  $details
     * @return array{payment: SubscriptionPayment, receipt: Receipt, subscription: Subscription, already_paid: bool}|array{already_paid: bool, payment: ?SubscriptionPayment, invoice: Invoice}
     */
    public function recordOnlinePayment(Invoice $invoice, array $details): array
    {
        return DB::transaction(function () use ($invoice, $details) {
            // Row lock serializes concurrent webhook deliveries.
            $invoice = Invoice::whereKey($invoice->getKey())->lockForUpdate()->firstOrFail();
            $trxId = strtoupper(trim((string) ($details['transaction_id'] ?? '')));

            if ($trxId === '') {
                throw new \InvalidArgumentException('recordOnlinePayment requires a transaction_id.');
            }

            $duplicate = SubscriptionPayment::where('invoice_id', $invoice->id)
                ->where('trx_id', $trxId)
                ->where('status', 'verified')
                ->first();

            if ($duplicate || ! $invoice->isOpen()) {
                return ['already_paid' => true, 'payment' => $duplicate, 'invoice' => $invoice];
            }

            $payment = SubscriptionPayment::create([
                'workspace_id' => $invoice->workspace_id,
                'subscription_id' => $invoice->subscription_id,
                'invoice_id' => $invoice->id,
                'method' => 'uddoktapay',
                'trx_id' => $trxId,
                'sender_msisdn' => $details['sender_number'] ?? null,
                'amount' => (float) ($details['amount'] ?? $invoice->amount),
                'paid_at' => now(),
                'status' => 'verified',
                'verified_by' => null,
                'verified_at' => now(),
                'notes' => "Online payment via UddoktaPay (invoice {$invoice->number}).",
            ]);

            if (! empty($details['uddoktapay_invoice_id']) && ! $invoice->uddoktapay_invoice_id) {
                $invoice->update(['uddoktapay_invoice_id' => $details['uddoktapay_invoice_id']]);
            }

            return array_merge(
                ['already_paid' => false],
                $this->fulfillVerifiedPayment($payment, null)
            );
        });
    }

    /**
     * Shared atomic fulfillment core (manual verify AND online pay):
     * payment → verified, invoice → paid, subscription activate/extend,
     * receipt issued, audit log, client notification.
     *
     * @return array{payment: SubscriptionPayment, receipt: Receipt, subscription: Subscription}
     */
    protected function fulfillVerifiedPayment(SubscriptionPayment $payment, ?User $admin): array
    {
        return DB::transaction(function () use ($payment, $admin) {
            $payment->loadMissing(['invoice.plan', 'workspace']);
            $invoice = $payment->invoice;
            $workspace = $payment->workspace;

            $before = [
                'payment_status' => $payment->status,
                'invoice_status' => $invoice->status,
            ];

            // 1. Mark payment verified.
            $payment->update([
                'status' => 'verified',
                'verified_by' => $admin?->id,
                'verified_at' => now(),
            ]);

            // 2. Mark invoice paid.
            $invoice->update(['status' => 'paid', 'paid_at' => now()]);

            // 3. Activate / extend the subscription.
            $subscription = $invoice->subscription
                ?? $workspace->subscription()->with('plan')->first();

            if ($subscription && $subscription->plan_id === $invoice->plan_id) {
                $subscription->update([
                    'status' => 'active',
                    'starts_at' => $invoice->period_start ?? $subscription->starts_at ?? now(),
                    'ends_at' => $invoice->period_end ?? $subscription->ends_at,
                    'cancel_at_period_end' => false,
                    'cancel_reason' => null,
                    'superseded_at' => null,
                ]);
            } else {
                $this->supersedeCurrent($workspace);
                $subscription = Subscription::create([
                    'workspace_id' => $workspace->id,
                    'plan_id' => $invoice->plan_id,
                    'status' => 'active',
                    'starts_at' => $invoice->period_start ?? now(),
                    'ends_at' => $invoice->period_end,
                    'notes' => "Activated via verified payment {$payment->trx_id} (invoice {$invoice->number}).",
                ]);
            }

            // 4. Issue receipt.
            $receipt = Receipt::create([
                'number' => $this->nextReceiptNumber(),
                'invoice_id' => $invoice->id,
                'payment_id' => $payment->id,
                'amount' => $payment->amount,
                'method' => $payment->method,
                'trx_id' => $payment->trx_id,
                'verified_by' => $admin?->id,
                'verified_at' => now(),
            ]);

            BillingAuditLog::log($workspace->id, 'payment_verified', $before, [
                'payment_id' => $payment->id,
                'trx_id' => $payment->trx_id,
                'receipt_number' => $receipt->number,
                'invoice_number' => $invoice->number,
                'subscription_id' => $subscription->id,
            ], $admin?->id, $admin ? 'admin' : 'system');

            $this->notifyClients($workspace, new PaymentVerified($payment->fresh(), $receipt));

            return [
                'payment' => $payment->fresh(),
                'receipt' => $receipt,
                'subscription' => $subscription->fresh('plan'),
            ];
        });
    }

    public function rejectPayment(SubscriptionPayment $payment, User $admin, string $reason): SubscriptionPayment
    {
        if (!$payment->isPending()) {
            throw new \LogicException("Payment {$payment->trx_id} is already {$payment->status}.");
        }

        $payment->update([
            'status' => 'rejected',
            'verified_by' => $admin->id,
            'verified_at' => now(),
            'notes' => $reason,
        ]);

        BillingAuditLog::log($payment->workspace_id, 'payment_rejected', [
            'payment_status' => 'pending',
        ], [
            'payment_id' => $payment->id,
            'trx_id' => $payment->trx_id,
            'reason' => $reason,
        ], $admin->id);

        $this->notifyClients($payment->workspace, new PaymentRejected($payment->fresh(), $reason));

        return $payment->fresh();
    }

    // ------------------------------------------------------------------
    // Plan changes (upgrade / downgrade)
    // ------------------------------------------------------------------

    /**
     * Upgrade: adjustment invoice for the price difference, effective
     * immediately. Downgrade: effective next cycle only (no refund —
     * stated on the pricing page), old plan stays current until ends_at.
     *
     * @return array{subscription: Subscription, invoice: ?Invoice, direction: string}
     */
    public function changePlan(Workspace $workspace, Plan $newPlan, User $admin): array
    {
        $current = $workspace->subscription()->with('plan')->first();
        $oldPlan = $current?->plan;

        return DB::transaction(function () use ($workspace, $newPlan, $admin, $current, $oldPlan) {
            $oldPrice = $oldPlan ? (float) $oldPlan->price_monthly : 0.0;
            $newPrice = (float) $newPlan->price_monthly;

            $isUpgrade = $newPrice > $oldPrice;
            $invoice = null;

            if ($isUpgrade) {
                // Effective immediately: supersede now, issue ADJ invoice.
                $this->supersedeCurrent($workspace);
                $subscription = Subscription::create([
                    'workspace_id' => $workspace->id,
                    'plan_id' => $newPlan->id,
                    'status' => 'active',
                    'starts_at' => now(),
                    'ends_at' => $current?->ends_at ?? now()->addMonth(),
                    'notes' => "Upgraded from {$oldPlan?->name} to {$newPlan->name} by admin.",
                ]);

                $difference = round($newPrice - $oldPrice, 2);
                if ($difference > 0) {
                    $invoice = $this->issueInvoice(
                        $workspace, $newPlan,
                        now(), $subscription->ends_at,
                        $difference, 3, $subscription, $admin, 'ADJ',
                    );
                }
            } else {
                // Downgrade (or same price): effective next cycle. The new
                // row is future-dated; Workspace::subscription() ignores
                // future starts_at, so the old plan stays current until
                // the cycle ends. The nightly job supersedes then.
                $cycleEnd = $current?->ends_at ?? now();
                $subscription = Subscription::create([
                    'workspace_id' => $workspace->id,
                    'plan_id' => $newPlan->id,
                    'status' => 'active',
                    'starts_at' => $cycleEnd,
                    'ends_at' => (clone $cycleEnd)->addMonth(),
                    'notes' => "Downgraded from {$oldPlan?->name} to {$newPlan->name}; effective {$cycleEnd->toDateTimeString()}.",
                ]);
            }

            BillingAuditLog::log($workspace->id, 'plan_changed', [
                'plan' => $oldPlan?->name,
                'plan_id' => $oldPlan?->id,
            ], [
                'plan' => $newPlan->name,
                'plan_id' => $newPlan->id,
                'direction' => $isUpgrade ? 'upgrade' : 'downgrade',
                'subscription_id' => $subscription->id,
                'adjustment_invoice' => $invoice?->number,
            ], $admin->id);

            $this->notifyClients($workspace, new PlanChanged(
                $subscription->fresh('plan'),
                $oldPlan?->name,
                $isUpgrade ? 'upgrade' : 'downgrade',
                $invoice,
            ));

            return [
                'subscription' => $subscription->fresh('plan'),
                'invoice' => $invoice,
                'direction' => $isUpgrade ? 'upgrade' : 'downgrade',
            ];
        });
    }

    // ------------------------------------------------------------------
    // Cancellation
    // ------------------------------------------------------------------

    public function cancelSubscription(Subscription $subscription, string $mode, ?string $reason, User $admin): Subscription
    {
        $before = ['status' => $subscription->status, 'cancel_at_period_end' => (bool) $subscription->cancel_at_period_end];

        if ($mode === 'immediate') {
            $subscription->update([
                'status' => 'cancelled',
                'cancel_reason' => $reason,
            ]);
        } else {
            $subscription->update([
                'cancel_at_period_end' => true,
                'cancel_reason' => $reason,
            ]);
        }

        BillingAuditLog::log($subscription->workspace_id, 'subscription_cancelled', $before, [
            'status' => $subscription->fresh()->status,
            'mode' => $mode,
            'reason' => $reason,
            'subscription_id' => $subscription->id,
        ], $admin->id);

        return $subscription->fresh('plan');
    }

    // ------------------------------------------------------------------
    // Subscription upsert helper (manual activation)
    // ------------------------------------------------------------------

    /**
     * Manual plan assignment: closes any current subscription rows
     * (superseded — history preserved, never deleted) and creates the new
     * one. Auto-issues an invoice for paid plans.
     */
    public function assignSubscription(Workspace $workspace, array $data, User $admin): array
    {
        return DB::transaction(function () use ($workspace, $data, $admin) {
            $before = $workspace->subscription()->with('plan')->first();
            $this->supersedeCurrent($workspace);

            $subscription = Subscription::create(array_merge($data, [
                'workspace_id' => $workspace->id,
            ]));

            BillingAuditLog::log($workspace->id, 'subscription_assigned', $before ? [
                'subscription_id' => $before->id,
                'plan' => $before->plan?->name,
                'status' => $before->status,
            ] : null, [
                'subscription_id' => $subscription->id,
                'plan_id' => $subscription->plan_id,
                'status' => $subscription->status,
            ], $admin->id);

            $invoice = null;
            $plan = Plan::find($subscription->plan_id);
            if ($plan && (float) $plan->price_monthly > 0 && $subscription->status === 'active') {
                $invoice = $this->issueInvoice(
                    $workspace, $plan,
                    $subscription->starts_at, $subscription->ends_at,
                    null, 3, $subscription, $admin,
                );
            }

            return ['subscription' => $subscription->fresh('plan'), 'invoice' => $invoice];
        });
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Close all current (non-superseded) subscription rows for a workspace.
     */
    public function supersedeCurrent(Workspace $workspace): int
    {
        return Subscription::where('workspace_id', $workspace->id)
            ->whereNull('superseded_at')
            ->update(['superseded_at' => now()]);
    }

    /**
     * Notify every client user of a workspace.
     */
    public function notifyClients(Workspace $workspace, $notification): void
    {
        try {
            $users = User::where('workspace_id', $workspace->id)
                ->where('role', 'client')
                ->where('is_active', true)
                ->get();

            foreach ($users as $user) {
                $user->notify($notification);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('thunderbot.billing.notify_failed', [
                'workspace_id' => $workspace->id,
                'notification' => get_class($notification),
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function paymentInstructions(): array
    {
        return PlatformSetting::get('billing_payment_instructions', [
            'bkash' => '', 'nagad' => '', 'rocket' => '', 'note' => '',
        ]) ?? ['bkash' => '', 'nagad' => '', 'rocket' => '', 'note' => ''];
    }
}
