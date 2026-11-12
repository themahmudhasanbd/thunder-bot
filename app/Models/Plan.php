<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'limits' => 'array',
        'price_monthly' => 'decimal:2',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Limit for a metric key, or null when unlimited / not configured.
     */
    public function limit(string $metric): ?int
    {
        $value = ($this->limits ?? [])[$metric] ?? null;

        return $value === null ? null : (int) $value;
    }
}
