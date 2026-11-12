<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProductImport extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id', 'product_source_id', 'user_id',
        'file_name', 'file_size', 'mime', 'parse_mode',
        'rows_parsed', 'rows_created', 'rows_skipped',
        'status', 'note',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'rows_parsed' => 'integer',
        'rows_created' => 'integer',
        'rows_skipped' => 'integer',
    ];
}
