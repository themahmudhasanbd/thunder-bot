<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Questions the AI could not answer (via the flag_unanswered tool) —
 * mined from chat so the store team can fill knowledge gaps.
 */
class UnansweredQuestion extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'resolved_at' => 'datetime',
    ];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }
}