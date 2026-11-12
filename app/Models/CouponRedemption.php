<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CouponRedemption extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'amount_discounted' => 'decimal:2',
    ];

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
