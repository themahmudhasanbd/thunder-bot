<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class SubscriptionPayment extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'verified_at' => 'datetime',
    ];

    public const METHODS = ['bkash', 'nagad', 'rocket', 'cash', 'uddoktapay'];

    public const STATUSES = ['pending', 'verified', 'rejected'];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function subscription()
    {
        return $this->belongsTo(Subscription::class);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function verifier()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function receipt()
    {
        return $this->hasOne(Receipt::class, 'payment_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
