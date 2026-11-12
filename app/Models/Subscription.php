<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'trial_ends_at' => 'datetime',
        'superseded_at' => 'datetime',
        'cancel_at_period_end' => 'boolean',
    ];

    public const STATUSES = ['trial', 'active', 'past_due', 'cancelled', 'expired'];

    /** Statuses that count as "currently entitled". */
    public const ACTIVE_STATUSES = ['trial', 'active'];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * Whether the subscription currently entitles the workspace to AI usage:
     * status is trial/active and neither the trial nor the overall period
     * has ended.
     */
    public function isActivePeriod(): bool
    {
        if (!in_array($this->status, self::ACTIVE_STATUSES, true)) {
            return false;
        }

        $now = now();

        if ($this->status === 'trial' && $this->trial_ends_at && $now->gt($this->trial_ends_at)) {
            return false;
        }

        if ($this->ends_at && $now->gt($this->ends_at)) {
            return false;
        }

        return true;
    }
}
