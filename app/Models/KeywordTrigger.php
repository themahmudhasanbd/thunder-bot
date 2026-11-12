<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Keyword trigger: when a customer message matches `keyword`
 * (contains/exact, case-insensitive, Unicode-aware), send
 * `response_text` and/or enroll the conversation in a drip sequence.
 */
class KeywordTrigger extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id', 'keyword', 'match_type', 'response_text',
        'drip_sequence_id', 'skip_ai', 'is_active', 'priority',
    ];

    protected $casts = [
        'skip_ai' => 'boolean',
        'is_active' => 'boolean',
        'priority' => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function dripSequence(): BelongsTo
    {
        return $this->belongsTo(DripSequence::class, 'drip_sequence_id');
    }

    /**
     * Check whether this trigger matches a customer message.
     */
    public function matches(?string $text): bool
    {
        if ($text === null || $text === '') {
            return false;
        }
        $keyword = mb_strtolower(trim($this->keyword));
        if ($keyword === '') {
            return false;
        }
        $haystack = mb_strtolower(trim($text));

        return $this->match_type === 'exact'
            ? $haystack === $keyword
            : mb_strpos($haystack, $keyword) !== false;
    }
}
