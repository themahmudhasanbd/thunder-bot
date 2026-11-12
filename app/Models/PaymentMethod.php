<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentMethod extends Model
{
    use HasUuids;

    public const PROVIDERS = ['bkash', 'nagad', 'rocket'];

    public const PROVIDER_LABELS = [
        'bkash' => 'bKash',
        'nagad' => 'Nagad',
        'rocket' => 'Rocket',
    ];

    protected $guarded = [];

    protected $casts = [
        'is_active' => 'boolean',
        'is_default' => 'boolean',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function displayName(): string
    {
        $label = self::PROVIDER_LABELS[$this->provider] ?? $this->provider;

        return trim($label.' '.($this->account_type === 'merchant' ? 'Merchant' : 'Personal').' '.($this->label ? "({$this->label})" : ''));
    }
}
