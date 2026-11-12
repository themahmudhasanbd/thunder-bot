<?php

namespace App\Services\ThunderBot;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Coupon redemption: validates, applies the discount to an order,
 * bumps usage counters and records the redemption. Workspace-scoped
 * by the caller (coupon must already belong to the order's workspace).
 */
class CouponService
{
    /**
     * Find an active coupon by code within a workspace (case-insensitive).
     */
    public static function findByCode(string $workspaceId, string $code): ?Coupon
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        return Coupon::where('workspace_id', $workspaceId)
            ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])
            ->first();
    }

    /**
     * Redeem a coupon against an already-created order.
     * Re-validates at redemption time; throws on invalid.
     * Returns the discount amount applied.
     */
    public static function redeem(Coupon $coupon, Order $order, ?string $phone = null): float
    {
        return DB::transaction(function () use ($coupon, $order, $phone) {
            $coupon = $coupon->fresh();
            $subtotal = (float) $order->total + (float) $order->discount_amount;

            $check = $coupon->validateForOrder($subtotal, $phone ?? $order->customer_phone);
            if (!$check['ok']) {
                throw new \RuntimeException($check['reason']);
            }
            $discount = (float) $check['discount'];

            $coupon->increment('used_count');

            CouponRedemption::create([
                'coupon_id' => $coupon->id,
                'workspace_id' => $coupon->workspace_id,
                'order_id' => $order->id,
                'customer_phone' => $phone ?? $order->customer_phone,
                'amount_discounted' => $discount,
            ]);

            $order->coupon_code = $coupon->code;
            $order->discount_amount = $discount;
            $order->total = round(max($subtotal - $discount, 0), 2);
            $order->save();

            return $discount;
        });
    }

    /**
     * Record the redemption bookkeeping for an order that already had its
     * discount applied (used by the order adapter). Validates again first.
     */
    public static function recordRedemption(Coupon $coupon, Order $order, float $discount): void
    {
        DB::transaction(function () use ($coupon, $order, $discount) {
            $coupon->increment('used_count');

            CouponRedemption::create([
                'coupon_id' => $coupon->id,
                'workspace_id' => $coupon->workspace_id,
                'order_id' => $order->id,
                'customer_phone' => $order->customer_phone,
                'amount_discounted' => $discount,
            ]);
        });
    }

    /**
     * Validate a code for a hypothetical subtotal without side effects.
     * Returns ['ok' => bool, 'discount' => float, 'reason' => ?string, 'coupon' => ?Coupon].
     */
    public static function preview(string $workspaceId, string $code, float $subtotal, ?string $phone = null): array
    {
        $coupon = static::findByCode($workspaceId, $code);
        if (!$coupon) {
            return ['ok' => false, 'discount' => 0.0, 'reason' => 'Coupon not found. Check the code and try again.', 'coupon' => null];
        }

        $check = $coupon->validateForOrder($subtotal, $phone);
        if (!$check['ok']) {
            return ['ok' => false, 'discount' => 0.0, 'reason' => $check['reason'], 'coupon' => $coupon];
        }

        return ['ok' => true, 'discount' => (float) $check['discount'], 'reason' => null, 'coupon' => $coupon];
    }
}
