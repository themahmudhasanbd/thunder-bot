<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Append-only billing audit trail. Never blocks the underlying action.
 */
class BillingAuditLog extends Model
{
    use HasUuids;

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
        'created_at' => 'datetime',
    ];

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Best-effort audit entry — swallows its own errors so billing actions
     * are never blocked by logging.
     */
    public static function log(
        string $workspaceId,
        string $action,
        ?array $before = null,
        ?array $after = null,
        ?string $actorId = null,
        string $actorType = 'admin',
    ): void {
        try {
            static::create([
                'workspace_id' => $workspaceId,
                'actor_id' => $actorId,
                'actor_type' => $actorType,
                'action' => $action,
                'before' => $before,
                'after' => $after,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('thunderbot.billing.audit_failed', [
                'workspace_id' => $workspaceId,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
