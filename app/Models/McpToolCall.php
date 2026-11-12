<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per MCP tools/call invocation — the API-access trail.
 * Pruned after 90 days by the mcp:prune-tool-calls command.
 */
class McpToolCall extends Model
{
    use HasUuids;

    protected $fillable = [
        'token_id',
        'user_id',
        'workspace_id',
        'tool_name',
        'args_json',
        'duration_ms',
        'status',
        'error_code',
        'ip',
    ];

    protected $casts = [
        'args_json' => 'array',
    ];
}
