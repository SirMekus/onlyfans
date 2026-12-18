<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

#[Fillable([
    'account_id', 'username', 'upstream_id', 'name', 'about', 'avatar_url', 'likes',
    'posts_count', 'photos_count', 'videos_count', 'subscribers_count', 'data', 'revision',
    'last_attempted_at', 'last_succeeded_at', 'last_failed_at', 'last_failure_reason',
    'last_failure_message', 'last_failure_status', 'consecutive_failures', 'next_refresh_at',
    'pending_refresh_id', 'refresh_queued_at',
])]
class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory, Searchable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'likes' => 'integer',
            'revision' => 'integer',
            'consecutive_failures' => 'integer',
            'last_attempted_at' => 'datetime',
            'last_succeeded_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'next_refresh_at' => 'datetime',
            'refresh_queued_at' => 'datetime',
        ];
    }

    public static function normalizeUsername(string $username): string
    {
        return strtolower(trim($username, " \t\n\r\0\x0B@/"));
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return HasMany<RefreshAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }

    /**
     * Profiles whose refresh is due and not already queued.
     *
     * @param  Builder<Profile>  $query
     */
    public function scopeDueForRefresh(Builder $query): void
    {
        $query->whereNull('pending_refresh_id')
            ->where(fn (Builder $query) => $query->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now()));
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
        ];
    }
}
