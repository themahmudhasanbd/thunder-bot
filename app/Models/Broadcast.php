<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Broadcast extends Model
{
    use HasUuids;

    protected $guarded = [];

    public const SEGMENTS = ['all', 'engaged_7d', 'ordered', 'no_order'];

    public const SEGMENT_LABELS = [
        'all' => 'Everyone reachable',
        'engaged_7d' => 'Active in last 7 days',
        'ordered' => 'Customers with orders',
        'no_order' => 'Chats with no order yet',
    ];

    public const STATUSES = ['draft', 'scheduled', 'sending', 'sent', 'cancelled'];

    protected $casts = [
        'scheduled_at' => 'datetime',
    ];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function page()
    {
        return $this->belongsTo(Page::class);
    }

    public function recipients()
    {
        return $this->hasMany(BroadcastRecipient::class);
    }

    /**
     * Conversations eligible for this broadcast's segment.
     * Always intersected with Meta's 24h messaging window, opt-out,
     * and human-handoff exclusions — broadcasts are compliant by construction.
     */
    public function recipientConversations()
    {
        $query = Conversation::where('page_id', $this->page_id)
            ->where('opted_out', false)
            ->where('status', '!=', 'human')
            ->where(function ($q) {
                $q->whereNull('human_active_until')
                    ->orWhere('human_active_until', '<', now());
            })
            ->where('last_customer_message_at', '>=', now()->subDay());

        match ($this->segment) {
            'engaged_7d' => $query->where('last_customer_message_at', '>=', now()->subDays(7)),
            'ordered' => $query->whereHas('orders'),
            'no_order' => $query->whereDoesntHave('orders'),
            default => null,
        };

        return $query->orderBy('last_customer_message_at', 'desc');
    }
}
