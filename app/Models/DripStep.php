<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DripStep extends Model
{
    use HasUuids;

    protected $fillable = ['drip_sequence_id', 'step_order', 'delay_minutes', 'message'];

    protected $casts = [
        'step_order' => 'integer',
        'delay_minutes' => 'integer',
    ];

    public function sequence(): BelongsTo
    {
        return $this->belongsTo(DripSequence::class, 'drip_sequence_id');
    }
}
