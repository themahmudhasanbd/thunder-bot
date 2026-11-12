<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BroadcastRecipient extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function broadcast()
    {
        return $this->belongsTo(Broadcast::class);
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }
}
