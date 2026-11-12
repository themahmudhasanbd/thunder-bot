<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    use HasUuids;

    protected $guarded = [];

    public const TYPES = ['percent', 'fixed'];

    protected $casts = [
        'value' => 'decimal:2',
        'min_order_amount' => 'decimal:2',
        'used_count' => 'integer',
        'max_uses' => 'integer',
        'per_customer_limit' => 'integer',
        'is_active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function redemptions()
    {
        return $this->hasMany(CouponRedemption::class);
    }

    /** Human-readable discount label, e.g. "10% off" or "৳50 off". */
    public function discountLabel(): string
    {
        if ($this->type === 'percent') {
            return rtrim(rtrim((string) $this->value, '0'), '.').'% off';
        }

        return '৳'.number_format((float) $this->value, 0).' off';
    }

    /**
     * Validate this coupon against an order subtotal + customer phone.
     * Pure read — never mutates. Returns ['ok' => true, 'discount' => float]
     * or ['ok' => false, 'reason' => string].
     */
    public function validateForOrder(float $subtotal, ?string $customerPhone): array
    {
        if (!$this->is_active) {
            return ['ok' => false, 'reason' => 'This coupon is no longer active.'];
        }

        $now = now();
        if ($this->starts_at && $now->lt($this->starts_at)) {
            return ['ok' => false, 'reason' => 'This coupon is not valid yet.'];
        }
        if ($this->ends_at && $now->gt($this->ends_at)) {
            return ['ok' => false, 'reason' => 'This coupon has expired.'];
        }

        if ($this->max_uses !== null && $this->used_count >= $this->max_uses) {
            return ['ok' => false, 'reason' => 'This coupon has reached its usage limit.'];
        }

        if ($subtotal < (float) $this->min_order_amount) {
            return [
                'ok' => false,
                'reason' => 'This coupon needs a minimum order of ৳'.number_format((float) $this->min_order_amount, 0).'.',
            ];
        }

        $phone = trim((string) $customerPhone);
        if ($phone !== '' && $this->per_customer_limit > 0) {
            $used = CouponRedemption::where('coupon_id', $this->id)
                ->where('customer_phone', $phone)
                ->count();
            if ($used >= $this->per_customer_limit) {
                return ['ok' => false, 'reason' => 'You have already used this coupon the maximum number of times.'];
            }
        }

        return ['ok' => true, 'discount' => $this->discountFor($subtotal)];
    }

    /** Discount amount for a subtotal, capped at the subtotal. */
    public function discountFor(float $subtotal): float
    {
        if ($subtotal <= 0) {
            return 0.0;
        }
        $discount = $this->type === 'percent'
            ? round($subtotal * ((float) $this->value) / 100, 2)
            : (float) $this->value;

        return round(min($discount, $subtotal), 2);
    }
}
