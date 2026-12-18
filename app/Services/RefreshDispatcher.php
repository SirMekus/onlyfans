<?php

namespace App\Services;

use App\Jobs\LegacyRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The only place refresh jobs are created. Claiming the profile's pending slot is an
 * atomic conditional UPDATE, so the scheduler, a manual trigger and a workload burst
 * cannot queue the same profile twice.
 */
class RefreshDispatcher
{
    /**
     * Queue a refresh unless one is already pending. Returns the refresh id or null.
     */
    public function dispatch(Profile $profile, ?string $runTag = null, ?string $handler = null): ?string
    {
        $refreshId = (string) Str::uuid();
        $stuckBefore = now()->subMinutes((int) config('refresh.schedule.stuck_after_minutes'));

        $claimed = Profile::query()
            ->whereKey($profile->getKey())
            ->where(fn ($query) => $query->whereNull('pending_refresh_id')->orWhere('refresh_queued_at', '<', $stuckBefore))
            ->update(['pending_refresh_id' => $refreshId, 'refresh_queued_at' => now()]);

        if ($claimed !== 1) {
            Log::channel('refresh')->debug('refresh.dispatch.skipped_pending', [
                'profile_id' => $profile->getKey(),
                'account_id' => $profile->account_id,
            ]);

            return null;
        }

        $this->push($profile, $refreshId, $runTag, $handler);

        return $refreshId;
    }

    /**
     * Push without the pending claim. Used by the legacy reproduction, which had no
     * de-duplication, and by tests that exercise duplicate delivery.
     */
    public function push(Profile $profile, string $refreshId, ?string $runTag = null, ?string $handler = null): void
    {
        $handler ??= config('refresh.handler');
        $job = $handler === 'legacy'
            ? new LegacyRefreshProfile($profile->getKey(), $refreshId, $runTag)
            : new RefreshProfile($profile->getKey(), $refreshId, $runTag);

        dispatch($job->onQueue(config('refresh.queue')));

        Log::channel('refresh')->info('refresh.dispatched', [
            'profile_id' => $profile->getKey(),
            'account_id' => $profile->account_id,
            'refresh_id' => $refreshId,
            'handler' => $handler,
            'run_tag' => $runTag,
        ]);
    }

    /**
     * Queue every due profile, streaming ids in chunks so memory stays flat.
     */
    public function dispatchDue(?int $limit = null): int
    {
        $count = 0;

        foreach (Profile::query()->dueForRefresh()->select(['id', 'account_id'])->lazyById((int) config('refresh.schedule.chunk')) as $profile) {
            if ($this->dispatch($profile) !== null) {
                $count++;
            }
            if ($limit !== null && $count >= $limit) {
                break;
            }
        }

        return $count;
    }
}
