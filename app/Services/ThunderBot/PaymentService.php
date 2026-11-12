<?php

namespace App\Services\ThunderBot;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentRequest;
use Illuminate\Support\Str;

/**
 * Advance/full payment collection over bKash / Nagad / Rocket.
 *
 * BD sellers take payment to a personal or merchant MFS number; the customer
 * sends money from their own wallet and shares the TrxID. This service builds
 * the payment request, its public link, and the instruction text the bot
 * sends in chat.
 */
class PaymentService
{
    /**
     * Create a payment request for an order (or a standalone amount).
     *
     * @throws \InvalidArgumentException when no usable payment method exists.
     */
    public static function createRequest(
        string $workspaceId,
        float $amount,
        ?string $provider = null,
        ?Order $order = null,
        ?string $conversationId = null,
        int $expiresHours = 48
    ): PaymentRequest {
        $method = self::resolveMethod($workspaceId, $provider);

        $request = PaymentRequest::create([
            'workspace_id' => $workspaceId,
            'order_id' => $order?->id,
            'conversation_id' => $conversationId,
            'payment_method_id' => $method->id,
            'provider' => $method->provider,
            'amount' => $amount,
            'currency' => 'BDT',
            'status' => 'pending',
            'token' => Str::random(48),
            'requested_at' => now(),
            'expires_at' => now()->addHours($expiresHours),
        ]);

        if ($order) {
            $order->update([
                'advance_amount' => $amount,
                'advance_status' => 'pending',
            ]);
        }

        return $request->load('paymentMethod');
    }

    public static function resolveMethod(string $workspaceId, ?string $provider = null): PaymentMethod
    {
        $query = PaymentMethod::where('workspace_id', $workspaceId)
            ->where('is_active', true);

        if ($provider) {
            $query->where('provider', $provider);
        } else {
            $query->orderByDesc('is_default');
        }

        $method = $query->first();

        if (!$method) {
            throw new \InvalidArgumentException(
                'No active payment method configured. Add a bKash/Nagad/Rocket number in Payments first.'
            );
        }

        return $method;
    }

    /**
     * Instruction text the bot sends to the customer (English; the AI
     * rephrases in the customer's language when needed).
     */
    public static function instructionText(PaymentRequest $request): string
    {
        $method = $request->paymentMethod ?? self::resolveMethod($request->workspace_id, $request->provider);
        $providerLabel = PaymentMethod::PROVIDER_LABELS[$request->provider] ?? $request->provider;
        $amount = number_format((float) $request->amount, 0);

        $lines = [
            "Please send ৳{$amount} via {$providerLabel} ({$method->account_type}) to:",
            $method->account_number,
        ];

        if ($request->order) {
            $lines[] = "Order ref: {$request->order->order_number}";
        }

        $lines[] = "Then reply here with your TrxID (e.g. 9HXK7P2M4Q) so we can confirm.";
        $lines[] = "Pay link: {$request->payUrl()}";

        return implode("\n", $lines);
    }

    /** Mark a request paid and sync the linked order's advance status. */
    public static function markPaid(PaymentRequest $request, ?string $trxId = null): PaymentRequest
    {
        $request->update([
            'status' => 'paid',
            'trx_id' => $trxId ?? $request->trx_id,
            'verified_at' => now(),
        ]);

        if ($request->order_id) {
            Order::where('id', $request->order_id)->update(['advance_status' => 'paid']);
        }

        return $request->fresh();
    }

    /** Customer submitted a TrxID — needs store verification. */
    public static function markVerifying(PaymentRequest $request, string $trxId): PaymentRequest
    {
        $request->update([
            'status' => 'verifying',
            'trx_id' => $trxId,
        ]);

        if ($request->order_id) {
            Order::where('id', $request->order_id)->update(['advance_status' => 'verifying']);
        }

        return $request->fresh();
    }

    public static function cancel(PaymentRequest $request): PaymentRequest
    {
        $request->update(['status' => 'cancelled']);

        if ($request->order_id) {
            Order::where('id', $request->order_id)->update(['advance_status' => 'none']);
        }

        return $request->fresh();
    }

    /** Expire stale open requests (called from scheduler / lazily). */
    public static function expireStale(): int
    {
        $ids = PaymentRequest::whereIn('status', ['pending', 'verifying'])
            ->where('expires_at', '<', now())
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        PaymentRequest::whereIn('id', $ids)->update(['status' => 'expired']);
        Order::whereIn('id', function ($q) use ($ids) {
            $q->select('order_id')->from('payment_requests')->whereIn('id', $ids);
        })->where('advance_status', '!=', 'paid')->update(['advance_status' => 'none']);

        return $ids->count();
    }
}
