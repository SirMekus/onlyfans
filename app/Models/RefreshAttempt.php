<?php

namespace App\Models;

use App\Enum\AttemptOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One upstream attempt for one refresh. This ledger, not the queue's "completed"
 * counter, is the source of truth for whether a profile was actually refreshed.
 */
#[Fillable([
    'refresh_id', 'profile_id', 'account_id', 'job_uuid', 'handler', 'attempt', 'outcome',
    'http_status', 'revision', 'likes', 'duration_ms', 'queue_wait_ms', 'message', 'run_tag', 'created_at',
])]
class RefreshAttempt extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outcome' => AttemptOutcome::class,
            'attempt' => 'integer',
            'revision' => 'integer',
            'likes' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Profile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }
}
