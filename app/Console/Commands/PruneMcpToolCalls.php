<?php

namespace App\Console\Commands;

use App\Models\McpToolCall;
use Illuminate\Console\Command;

/**
 * Prune MCP tool-call audit rows older than 90 days.
 */
class PruneMcpToolCalls extends Command
{
    protected $signature = 'mcp:prune-tool-calls {--days=90 : Retention window in days}';
    protected $description = 'Delete mcp_tool_calls rows older than the retention window (default 90 days).';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);

        $deleted = McpToolCall::where('created_at', '<', $cutoff)->delete();

        $this->info("Pruned {$deleted} mcp_tool_calls rows older than {$cutoff->toDateTimeString()}.");

        return self::SUCCESS;
    }
}
