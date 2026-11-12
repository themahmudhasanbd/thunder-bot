<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Conversation extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'last_message_at' => 'datetime',
        'last_customer_message_at' => 'datetime',
        'human_active_until' => 'datetime',
        'opted_out' => 'boolean',
    ];

    /**
     * Whether a human admin is currently active in this chat —
     * the AI must stay silent until this passes.
     */
    public function humanActive(): bool
    {
        return $this->human_active_until && $this->human_active_until->isFuture();
    }

    public function page()
    {
        return $this->belongsTo(Page::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class)->orderBy('created_at');
    }

    public function customerMemories()
    {
        return $this->hasMany(CustomerMemory::class)->orderBy('created_at');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}