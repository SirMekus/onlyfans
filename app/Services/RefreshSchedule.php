<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class RefreshSchedule
{
    /**
     * Profiles strictly above the threshold (100,000 likes) refresh every 24 hours;
     * everything else, including exactly 100,000 and never-fetched profiles, every 72.
     */
    public function intervalHours(?int $likes): int
    {
        return $likes !== null && $likes > (int) config('refresh.schedule.likes_threshold')
            ? (int) config('refresh.schedule.high_interval_hours')
            : (int) config('refresh.schedule.low_interval_hours');
    }

    public function nextAfterSuccess(?int $likes, ?CarbonInterface $from = null): CarbonImmutable
    {
        return CarbonImmutable::instance($from ?? now())->addHours($this->intervalHours($likes));
    }

    /**
     * After a final failure retry sooner (15m, 30m, 1h, ...) but never later than the
     * normal interval for the profile's last valid data.
     */
    public function nextAfterFailure(?int $likes, int $consecutiveFailures, ?CarbonInterface $from = null): CarbonImmutable
    {
        $minutes = (int) config('refresh.schedule.failure_backoff_minutes') * (2 ** max(0, $consecutiveFailures - 1));
        $minutes = min($minutes, $this->intervalHours($likes) * 60);

        return CarbonImmutable::instance($from ?? now())->addMinutes($minutes);
    }
}
