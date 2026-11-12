<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartSession extends Model
{
    use HasUuids;

    public const STATUSES = ['active', 'abandoned', 'recovered', 'ordered'];

    protected $guarded = [];

    protected $casts = [
        'items' => 'array',
        'last_activity_at' => 'datetime',
        'abandoned_at' => 'datetime',
        'recovered_at' => 'datetime',
        'reminders_sent' => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function itemNames(int $limit = 3): string
    {
        return collect($this->items ?? [])
            ->pluck('name')
            ->filter()
            ->take($limit)
            ->implode(', ');
    }
}
