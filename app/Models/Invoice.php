<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'period_start' => 'datetime',
        'period_end' => 'datetime',
        'due_at' => 'datetime',
        'issued_at' => 'datetime',
        'paid_at' => 'datetime',
        'reminder_stage' => 'integer',
    ];

    public const STATUSES = ['draft', 'issued', 'paid', 'void'];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function subscription()
    {
        return $this->belongsTo(Subscription::class);
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }

    public function payments()
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    public function receipts()
    {
        return $this->hasMany(Receipt::class);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['draft', 'issued'], true);
    }

    public function daysOverdue(): int
    {
        if (!$this->due_at || $this->status === 'paid' || $this->status === 'void') {
            return 0;
        }

        $diff = now()->diffInDays($this->due_at, false);

        return $diff < 0 ? (int) abs($diff) : 0;
    }
}
