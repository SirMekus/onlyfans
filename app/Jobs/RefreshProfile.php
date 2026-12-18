<?php

namespace App\Jobs;

use App\Enum\AttemptOutcome;
use App\Models\Profile;
use App\Repositories\OnlyFans;
use App\Services\AccountGate;
use App\Services\AttemptLedger;
use App\Services\ProfileStore;
use App\Services\ResponseClassifier;
use App\Support\Backoff;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Refreshes one profile through its account, one upstream attempt per execution.
 *
 * A "completed" queue job means nothing on its own here: the outcome of every
 * attempt is written to refresh_attempts and the profile row keeps last attempt,
 * last success and last failure separately.
 */
class RefreshProfile implements ShouldQueue
{
    use Queueable;

    public const HANDLER = 'v2';

    /** Retries are bounded by retryUntil() and max_upstream_attempts, not by $tries. */
    public ?int $tries = null;

    public int $timeout;

    public bool $failOnTimeout = false;

    public float $queuedAt;

    public function __construct(
        public int $profileId,
        public string $refreshId,
        public ?string $runTag = null,
    ) {
        $this->timeout = (int) config('refresh.job_timeout');
        $this->queuedAt = microtime(true);
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->setTimestamp((int) $this->queuedAt + (int) config('refresh.retry_window'));
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("profile-refresh:{$this->profileId}"))
                ->releaseAfter(random_int(2, 5))
                ->expireAfter($this->timeout + 10),
        ];
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return array_values(array_filter(["profile:{$this->profileId}", "refresh:{$this->refreshId}", $this->runTag ? "run:{$this->runTag}" : null]));
    }

    public function handle(
        OnlyFans $client,
        ResponseClassifier $classifier,
        ProfileStore $store,
        AccountGate $gate,
        AttemptLedger $ledger,
    ): void {
        $profile = Profile::query()->with('account')->find($this->profileId);
        if ($profile === null) {
            return;
        }
        $account = $profile->account;

        Context::add([
            'account_id' => $account->getKey(),
            'profile_id' => $profile->getKey(),
            'refresh_id' => $this->refreshId,
            'job_uuid' => $this->jobUuid(),
            'queue_attempt' => $this->attempts(),
        ]);
        $log = Log::channel('refresh');

        $previousAttempts = $ledger->upstreamAttempts($this->refreshId);
        if ($ledger->isFinished($this->refreshId) || $previousAttempts >= (int) config('refresh.max_upstream_attempts')) {
            $ledger->record($profile, $this->refreshId, self::HANDLER, AttemptOutcome::DuplicateSkipped, $this->meta(['message' => 'refresh already finished']));
            $log->warning('refresh.duplicate_skipped');

            return;
        }

        if (($cooldown = $gate->cooldownRemaining($account)) > 0) {
            $delay = $cooldown + random_int(0, 3);
            $log->info('refresh.deferred.account_cooldown', ['delay_s' => $delay]);
            $this->release($delay);

            return;
        }

        if (($wait = $gate->throttle($account)) > 0) {
            $log->debug('refresh.deferred.account_paced', ['delay_s' => $wait]);
            $this->release($wait);

            return;
        }

        $slot = $gate->acquireSlot($account);
        if ($slot === null) {
            $log->debug('refresh.deferred.account_busy', ['delay_s' => 1]);
            $this->release(1);

            return;
        }

        $attempt = $previousAttempts + 1;
        Context::add('upstream_attempt', $attempt);

        try {
            $result = $client->fetch($account, $profile->username);
        } finally {
            $slot->release();
        }

        $classification = $classifier->classify($result, $profile->username);
        $outcome = $classification->outcome;

        if ($outcome !== AttemptOutcome::RateLimited && $result->header('x-rate-limit-remaining-minute') === '0') {
            $gate->pause($account, ResponseClassifier::RATE_LIMIT_WINDOW_SECONDS);
        }

        if ($classification->profile !== null) {
            $outcome = $store->accept($profile, $classification->profile);
            $gate->succeeded($account);
            $this->crashAfterWriteIfRequested($profile);
        }

        $ledger->record($profile, $this->refreshId, self::HANDLER, $outcome, $this->meta([
            'attempt' => $attempt,
            'http_status' => $classification->httpStatus,
            'revision' => $classification->profile?->revision,
            'likes' => $classification->profile?->likes,
            'duration_ms' => $result->durationMs,
            'message' => $classification->message,
        ]));

        $context = [
            'outcome' => $outcome->value,
            'http_status' => $classification->httpStatus,
            'duration_ms' => $result->durationMs,
            'revision' => $classification->profile?->revision,
            'detail' => $classification->message,
        ];

        if ($outcome->isTerminal()) {
            if (! $outcome->isSuccessfulRefresh() && $outcome !== AttemptOutcome::StaleIgnored) {
                $store->failed($profile, $outcome, $classification->message, $classification->httpStatus);
            }
            $store->finish($profile, $this->refreshId);
            $log->log($outcome->isSuccessfulRefresh() || $outcome === AttemptOutcome::StaleIgnored ? 'info' : 'warning', 'refresh.finished', $context);

            return;
        }

        $store->attempted($profile);

        if ($attempt >= (int) config('refresh.max_upstream_attempts')) {
            $store->failed($profile, $outcome, "gave up after {$attempt} attempts: {$classification->message}", $classification->httpStatus);
            $store->finish($profile, $this->refreshId);
            $log->error('refresh.finished.retries_exhausted', $context);

            return;
        }

        $delay = $outcome === AttemptOutcome::RateLimited
            ? $gate->rateLimited($account, $classification->retryAfterSeconds) + random_int(0, 2)
            : Backoff::fullJitter($attempt, (float) config('refresh.backoff.base_seconds'), (float) config('refresh.backoff.cap_seconds'));

        $log->warning('refresh.retry_scheduled', $context + ['delay_s' => $delay]);
        $this->release($delay);
    }

    /**
     * Called by the worker when the job is given up on (retry window passed, or the
     * worker killed it on timeout too often). Never leave a profile stuck as pending.
     */
    public function failed(?Throwable $exception): void
    {
        $profile = Profile::query()->find($this->profileId);
        if ($profile === null) {
            return;
        }

        $store = app(ProfileStore::class);
        $store->failed($profile, AttemptOutcome::Timeout, 'job failed: '.($exception?->getMessage() ?? 'unknown'), null);
        $store->finish($profile, $this->refreshId);

        Log::channel('refresh')->error('refresh.job_failed', [
            'profile_id' => $this->profileId,
            'refresh_id' => $this->refreshId,
            'exception' => $exception ? $exception::class : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function meta(array $attributes): array
    {
        return $attributes + [
            'job_uuid' => $this->jobUuid(),
            'run_tag' => $this->runTag,
            'queue_wait_ms' => (int) max(0, round((microtime(true) - $this->queuedAt) * 1000)),
        ];
    }

    private function jobUuid(): ?string
    {
        try {
            return $this->job?->uuid();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Local fault injection: SIGKILL this worker after the profile write but before
     * the attempt is recorded and the job acknowledged. See `workload:crash`.
     */
    private function crashAfterWriteIfRequested(Profile $profile): void
    {
        if (! config('refresh.chaos_enabled') || ! function_exists('posix_kill')) {
            return;
        }

        if (Cache::pull("chaos:crash-after-write:{$profile->getKey()}")) {
            Log::channel('refresh')->critical('chaos.killing_worker_after_write', ['pid' => getmypid()]);
            posix_kill(getmypid(), SIGKILL);
        }
    }
}
