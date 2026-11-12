<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * Per-workspace courier credentials. The `credentials` column is stored
 * encrypted; it is never returned to the dashboard API.
 */
class CourierConfig extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id', 'provider', 'is_active', 'is_default', 'credentials', 'settings',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'settings' => 'array',
    ];

    protected $hidden = ['credentials'];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function setCredentialsAttribute(array $value): void
    {
        $this->attributes['credentials'] = Crypt::encryptString(json_encode($value));
    }

    public function decryptedCredentials(): array
    {
        try {
            return json_decode(Crypt::decryptString($this->attributes['credentials']), true) ?? [];
        } catch (\Throwable) {
            return [];
        }
    }
}
