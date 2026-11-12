<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Workspace extends Model
{
    use HasUuids;

    protected $guarded = [];

    /**
     * The encrypted Meta user token from OAuth connect — write-only,
     * never serialized to any API response.
     */
    protected $hidden = ['meta_user_token'];

    protected $casts = [
        'settings' => 'array',
    ];

    public function pages()
    {
        return $this->hasMany(Page::class);
    }

    public function productSources()
    {
        return $this->hasMany(ProductSource::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class)->orderByDesc('created_at');
    }

    /**
     * The currently effective subscription: the latest non-superseded row
     * whose period has started. Future-dated plan changes are not current
     * until their starts_at passes (the nightly job supersedes the old
     * row at that point). Null when the workspace never had one.
     */
    public function subscription()
    {
        return $this->hasOne(Subscription::class)
            ->whereNull('superseded_at')
            ->where(function ($q) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Effective plan via the latest subscription. Null when the workspace
     * has no subscription — PlanLimitService falls back to the Free plan.
     */
    public function plan(): ?Plan
    {
        return $this->subscription?->plan;
    }

    /** Read one settings key with a default. */
    public function setting(string $key, $default = null)
    {
        return ($this->settings ?? [])[$key] ?? $default;
    }

    /** Merge keys into the settings JSON. */
    public function updateSettings(array $values): void
    {
        $this->update(['settings' => array_merge($this->settings ?? [], $values)]);
    }
}