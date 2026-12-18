<?php

namespace App\Jobs;

use App\Enum\AttemptOutcome;
use App\Helpers\LegacyProfileHandler;
use App\Models\Profile;
use App\Repositories\OnlyFans;
use App\Services\AttemptLedger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * INCIDENT REPRODUCTION ONLY: the job as it ran before the fix.
 *
 *  - retries inside the worker with blocking sleeps (Http::retry), so a rate-limited
 *    account holds worker processes while it waits;
 *  - no per-account limit, no de-duplication, no revision check;
 *  - whatever response comes back last is parsed by LegacyProfileHandler, written over
 *    the stored row and recorded as a success.
 *
 * Only the attempt ledger rows are added (instrumentation, so before/after can be compared).
 */
class LegacyRefreshProfile implements ShouldQueue
{
    use Queueable;

    public const HANDLER = 'legacy';

    public int $tries = 1;

    public int $timeout;

    public float $queuedAt;

    public function __construct(
        public int $profileId,
        public string $refreshId,
        public ?string $runTag = null,
    ) {
        $this->timeout = (int) config('refresh.job_timeout');
        $this->queuedAt = microtime(true);
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return array_values(array_filter(["profile:{$this->profileId}", 'legacy', $this->runTag ? "run:{$this->runTag}" : null]));
    }

    public function handle(OnlyFans $client, LegacyProfileHandler $handler, AttemptLedger $ledger): void
    {
        $profile = Profile::query()->with('account')->findOrFail($this->profileId);
        $path = $client->profilePath($profile->username);
        $startedAt = microtime(true);
        $waitMs = (int) round(($startedAt - $this->queuedAt) * 1000);

        try {
            /** @var Response $response */
            $response = $client->request($profile->account)
                ->retry(3, 1000, fn ($exception) => true, throw: false)
                ->get($path);
        } catch (ConnectionException $exception) {
            $response = new Response(new \GuzzleHttp\Psr7\Response(599, [], ''));
        }

        $parsed = $handler->parse($response);

        // The original write: no status, revision or validation checks.
        $profile->forceFill([
            'likes' => $parsed->likes,
            'revision' => $parsed->revision ?? $profile->revision,
            'name' => $parsed->name ?? $profile->name,
            'data' => $parsed->data,
            'last_attempted_at' => now(),
            'last_succeeded_at' => now(),
            'next_refresh_at' => now()->addHours($parsed->likes > 100000 ? 24 : 72),
        ])->save();

        $ledger->record($profile, $this->refreshId, self::HANDLER, AttemptOutcome::Succeeded, [
            'attempt' => 1,
            'http_status' => $response->status(),
            'revision' => $profile->revision,
            'likes' => $profile->likes,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'queue_wait_ms' => $waitMs,
            'run_tag' => $this->runTag,
            'message' => 'legacy handler marks every response successful',
        ]);

        Profile::query()->whereKey($profile->getKey())->where('pending_refresh_id', $this->refreshId)
            ->update(['pending_refresh_id' => null, 'refresh_queued_at' => null]);

        Log::channel('refresh')->info('legacy.refresh.completed', [
            'profile_id' => $profile->getKey(),
            'account_id' => $profile->account_id,
            'http_status' => $response->status(),
            'likes' => $profile->likes,
        ]);
    }
}
