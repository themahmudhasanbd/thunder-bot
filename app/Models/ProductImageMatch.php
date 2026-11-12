<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProductImageMatch extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'matched_product' => 'array',
        'confidence' => 'float',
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
