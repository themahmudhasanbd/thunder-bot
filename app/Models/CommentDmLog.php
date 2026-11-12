<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CommentDmLog extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'message_sent' => 'boolean',
        'ai_generated' => 'boolean',
    ];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function page()
    {
        return $this->belongsTo(Page::class);
    }
}
