<?php

namespace App\Services;

use App\Models\Account;
use App\Support\Backoff;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Per-account isolation:
 *  - a cooldown shared by every job of an account once the upstream rate-limits it,
 *  - optional pacing (requests_per_second) so recovery after a cooldown is spread out
 *    instead of a burst that trips the upstream limit again, and
 *  - a small concurrency cap, so one slow or failing account can hold at most
 *    max_concurrency worker processes no matter how many of its jobs are queued.
 */
class AccountGate
{
    public function cooldownRemaining(Account $account): int
    {
        $until = (int) Cache::get($this->key($account, 'cooldown_until'), 0);

        return max(0, $until - time());
    }

    /**
     * Start (or extend) the account cooldown. Returns the seconds until it ends.
     */
    public function rateLimited(Account $account, ?int $retryAfterSeconds): int
    {
        // Concurrent 429s from the same burst belong to one episode: only grow the
        // backoff when no cooldown is active, or the cooldown overshoots the outage.
        if ($this->cooldownRemaining($account) > 0) {
            $streak = max(1, $this->streak($account));
        } else {
            $streak = (int) Cache::increment($this->key($account, 'rate_limit_streak'));
            Cache::put($this->key($account, 'rate_limit_streak'), $streak, 3600);
        }

        $seconds = $retryAfterSeconds !== null
            ? min($retryAfterSeconds, (int) config('refresh.rate_limit.max_retry_after_seconds'))
            : Backoff::fullJitter(
                $streak,
                (float) config('refresh.rate_limit.base_seconds'),
                (float) config('refresh.rate_limit.cap_seconds'),
            );

        $this->pause($account, $seconds);

        return $this->cooldownRemaining($account);
    }

    /**
     * Hold every job of the account for $seconds without counting it as a rate
     * limit, e.g. when the upstream reports the quota is spent before it says 429.
     */
    public function pause(Account $account, int $seconds): void
    {
        $until = max((int) Cache::get($this->key($account, 'cooldown_until'), 0), time() + max(1, $seconds));
        Cache::put($this->key($account, 'cooldown_until'), $until, $until - time() + 60);
    }

    /**
     * Take one request token for the account. Returns 0 when the request may go
     * ahead, otherwise the seconds until a token is available.
     */
    public function throttle(Account $account): int
    {
        $perSecond = $account->requests_per_second;
        if ($perSecond === null || $perSecond < 1) {
            return 0;
        }

        $key = $this->key($account, 'rps');
        if (RateLimiter::tooManyAttempts($key, $perSecond)) {
            return max(1, RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 1);

        return 0;
    }

    public function succeeded(Account $account): void
    {
        Cache::forget($this->key($account, 'rate_limit_streak'));
    }

    public function streak(Account $account): int
    {
        return (int) Cache::get($this->key($account, 'rate_limit_streak'), 0);
    }

    /**
     * Try to take one of the account's concurrency slots. The lock TTL outlives the
     * job timeout so a killed worker's slot frees itself.
     */
    public function acquireSlot(Account $account): ?Lock
    {
        $ttl = (int) config('refresh.job_timeout') + 10;

        for ($slot = 0; $slot < max(1, $account->max_concurrency); $slot++) {
            $lock = Cache::lock($this->key($account, "slot:{$slot}"), $ttl);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    private function key(Account $account, string $suffix): string
    {
        return "account-gate:{$account->getKey()}:{$suffix}";
    }
}
