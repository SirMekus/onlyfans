<?php

namespace App\Console\Commands;

use App\Enum\AttemptOutcome;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\RefreshDispatcher;
use App\Support\FakeUpstream;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

#[Signature('workload:run
    {--handler=v2 : v2 (fixed) or legacy (incident reproduction)}
    {--busy=30 : profiles on the rate-limited account}
    {--calm=10 : profiles on the healthy account}
    {--storm=8 : seconds the busy account answers 429 (no Retry-After) / empty 500}
    {--rate=4 : busy account requests/second allowed after the storm (0 = unlimited)}
    {--error-ratio=0.2 : share of storm responses that are empty-body 500s}
    {--pace=3 : requests/second the service allows itself on wl-busy (0 = no pacing; v2 only)}
    {--timeout=180 : give up waiting after this many seconds}')]
#[Description('Repeatable two-account workload against the local fake upstream; reports refreshes, attempts and queue age')]
class RunWorkload extends Command
{
    private const BASE_LIKES = 120000;

    public function handle(RefreshDispatcher $dispatcher, FakeUpstream $upstream): int
    {
        $handler = (string) $this->option('handler');
        if (! in_array($handler, ['v2', 'legacy'], true)) {
            $this->error('--handler must be v2 or legacy');

            return self::INVALID;
        }
        if (! $this->preflight()) {
            return self::FAILURE;
        }

        $runTag = $handler.'-'.now()->format('Ymd-His');
        $busyCount = (int) $this->option('busy');
        $calmCount = (int) $this->option('calm');

        $upstream->reset();
        Account::query()->whereIn('name', ['wl-busy', 'wl-calm'])->get()->each->delete();

        $busy = $this->seedAccount('wl-busy', $busyCount, $upstream);
        $busy->update(['requests_per_second' => (int) $this->option('pace') ?: null]);
        $calm = $this->seedAccount('wl-calm', $calmCount, $upstream);

        $upstream->configureAccount('wl-busy', [
            'storm_seconds' => (float) $this->option('storm'),
            'rate_per_sec' => (int) $this->option('rate'),
            'error_ratio' => (float) $this->option('error-ratio'),
        ]);
        $upstream->configureAccount('wl-calm', []);

        $this->info("Run {$runTag}: {$busyCount} busy + {$calmCount} calm profiles, storm {$this->option('storm')}s, then {$this->option('rate')} req/s on wl-busy.");

        $startedAt = microtime(true);
        $suppressed = 0;
        // The burst lands first, so calm work queues up behind it (head-of-line).
        foreach ([$busy, $calm] as $account) {
            foreach ($account->profiles()->orderBy('id')->get() as $profile) {
                $dispatcher->dispatch($profile, $runTag, $handler);
            }
        }
        // Duplicate trigger for every calm profile (e.g. scheduler + manual refresh).
        foreach ($calm->profiles()->orderBy('id')->get() as $profile) {
            if ($handler === 'legacy') {
                $dispatcher->push($profile, (string) Str::uuid(), $runTag, $handler);
            } elseif ($dispatcher->dispatch($profile, $runTag, $handler) === null) {
                $suppressed++;
            }
        }

        $samples = $this->waitForDrain([$busy, $calm], $startedAt, (int) $this->option('timeout'));
        $elapsed = microtime(true) - $startedAt;

        $report = [
            'run_tag' => $runTag,
            'handler' => $handler,
            'parameters' => [
                'busy_profiles' => $busyCount, 'calm_profiles' => $calmCount,
                'storm_seconds' => (float) $this->option('storm'), 'busy_rate_per_sec' => (int) $this->option('rate'),
                'error_ratio' => (float) $this->option('error-ratio'),
                'horizon_max_processes' => (int) config('horizon.defaults.supervisor-refresh.maxProcesses'),
                'account_max_concurrency' => $busy->max_concurrency,
                'busy_account_pace_per_sec' => $handler === 'v2' ? $busy->requests_per_second : 'n/a (legacy ignores it)',
                'worker_poll_sleep_seconds' => (int) config('horizon.defaults.supervisor-refresh.sleep'),
                'max_upstream_attempts' => (int) config('refresh.max_upstream_attempts'),
            ],
            'elapsed_seconds' => round($elapsed, 1),
            'duplicate_dispatches_suppressed' => $suppressed,
            'accounts' => [
                'wl-busy' => $this->accountReport($busy, $runTag, $upstream, $samples),
                'wl-calm' => $this->accountReport($calm, $runTag, $upstream, $samples),
            ],
            'max_oldest_waiting_job_age_seconds' => round(max(array_column($samples, 'oldest_all') ?: [0]), 1),
        ];

        Storage::disk('local')->put("workload/{$runTag}.json", json_encode($report, JSON_PRETTY_PRINT));
        $this->render($report);
        $this->line('Report: '.Storage::disk('local')->path("workload/{$runTag}.json"));

        return self::SUCCESS;
    }

    private function preflight(): bool
    {
        if (config('queue.default') !== 'redis') {
            $this->error('QUEUE_CONNECTION must be redis.');

            return false;
        }
        if (app(MasterSupervisorRepository::class)->all() === []) {
            $this->error('Horizon is not running. Start it with: php artisan horizon');

            return false;
        }
        try {
            Http::timeout(3)->get(rtrim((string) config('services.fans.base_url'), '/').'/api/profiles/__preflight');
        } catch (Throwable) {
            $this->error('Fake upstream not reachable at '.config('services.fans.base_url').'. Start it with: PHP_CLI_SERVER_WORKERS=8 php artisan serve --port=8081 and set FANS_API_URL=http://127.0.0.1:8081/_upstream');

            return false;
        }
        if (($size = Queue::size(config('refresh.queue'))) > 0) {
            $this->warn("The refresh queue still holds {$size} job(s) from an earlier run; results may be mixed.");
        }

        return true;
    }

    private function seedAccount(string $name, int $count, FakeUpstream $upstream): Account
    {
        $account = Account::query()->create([
            'name' => $name,
            'max_concurrency' => 2,
            'credentials' => ['api_key' => $name],
        ]);

        for ($i = 1; $i <= $count; $i++) {
            $username = sprintf('%s-%03d', $name, $i);
            // Last valid data in the old format: likes 120000+i, revision 10.
            Profile::query()->create([
                'account_id' => $account->id,
                'username' => $username,
                'likes' => self::BASE_LIKES + $i,
                'revision' => 10,
                'data' => ['username' => $username, 'likes' => self::BASE_LIKES + $i],
                'last_attempted_at' => now()->subDays(2),
                'last_succeeded_at' => now()->subDays(2),
            ]);
            // Upstream now serves the changed format: profile.likes = 121000+i, revision 11.
            $upstream->setProfile($username, 'nested_profile', self::BASE_LIKES + 1000 + $i, 11);
        }

        return $account;
    }

    /**
     * @param  list<Account>  $accounts
     * @return list<array<string, float|int>>
     */
    private function waitForDrain(array $accounts, float $startedAt, int $timeout): array
    {
        $samples = [];
        $bar = $this->output->createProgressBar();
        $bar->setFormat(' %elapsed:6s% pending: %message%');

        while (microtime(true) - $startedAt < $timeout) {
            $sample = ['t' => round(microtime(true) - $startedAt, 2), 'oldest_all' => 0.0];
            $pendingTotal = 0;
            foreach ($accounts as $account) {
                $pending = Profile::query()->where('account_id', $account->id)->whereNotNull('pending_refresh_id');
                $count = (clone $pending)->count();
                $oldest = (clone $pending)->min('refresh_queued_at');
                $age = $oldest ? max(0, now()->diffInMilliseconds($oldest, true) / 1000) : 0.0;
                $sample["pending_{$account->name}"] = $count;
                $sample["oldest_{$account->name}"] = round($age, 2);
                $sample['oldest_all'] = max($sample['oldest_all'], $age);
                $pendingTotal += $count;
            }
            $samples[] = $sample;
            $bar->setMessage(collect($accounts)->map(fn ($a) => "{$a->name}={$sample["pending_{$a->name}"]}")->implode(' ').sprintf(' oldest=%.1fs', $sample['oldest_all']));
            $bar->advance();

            if ($pendingTotal === 0 && $this->queueIsEmpty()) {
                break;
            }
            usleep(250_000);
        }
        $bar->finish();
        $this->newLine(2);

        return $samples;
    }

    private function queueIsEmpty(): bool
    {
        // Legacy duplicates are not tracked by the pending marker, so also wait for the queue itself.
        // RedisQueue::size() counts ready + delayed + reserved jobs.
        return Queue::connection('redis')->size(config('refresh.queue')) === 0;
    }

    /**
     * @param  list<array<string, float|int>>  $samples
     * @return array<string, mixed>
     */
    private function accountReport(Account $account, string $runTag, FakeUpstream $upstream, array $samples): array
    {
        $attempts = RefreshAttempt::query()->where('account_id', $account->id)->where('run_tag', $runTag);

        $byStatus = [];
        foreach ($upstream->counters() as $key => $count) {
            [$name, $status] = explode(':', $key);
            if ($name === $account->name) {
                $byStatus[$status] = $count;
            }
        }
        ksort($byStatus);
        $requests = array_sum($byStatus);

        $reportedSuccesses = (clone $attempts)->whereIn('outcome', [AttemptOutcome::Succeeded->value, AttemptOutcome::Unchanged->value])->count();
        $profiles = Profile::query()->where('account_id', $account->id)->get();
        $correct = $profiles->filter(fn (Profile $p) => $p->revision === 11 && $p->likes === self::BASE_LIKES + 1000 + (int) substr($p->username, -3))->count();
        $verifiedRefreshes = (clone $attempts)
            ->whereIn('outcome', [AttemptOutcome::Succeeded->value, AttemptOutcome::Unchanged->value])
            ->where('http_status', 200)->whereNotNull('likes')->where('likes', '>', 0)
            ->distinct()->count('profile_id');

        $drainedAt = null;
        foreach ($samples as $sample) {
            if (($sample["pending_{$account->name}"] ?? 1) === 0) {
                $drainedAt = $sample['t'];
                break;
            }
        }

        $timeline = [];
        $runStart = $samples === [] ? now() : now()->subMilliseconds((int) (end($samples)['t'] * 1000));
        foreach ((clone $attempts)->whereIn('outcome', [AttemptOutcome::Succeeded->value, AttemptOutcome::Unchanged->value])->pluck('created_at') as $at) {
            $bucket = (int) (floor(max(0, $runStart->diffInMilliseconds($at, false)) / 2000) * 2);
            $timeline[$bucket.'s'] = ($timeline[$bucket.'s'] ?? 0) + 1;
        }
        uksort($timeline, fn ($a, $b) => (int) $a <=> (int) $b);

        $waits = (clone $attempts)->where('attempt', '<=', 1)->pluck('queue_wait_ms')->filter()->sort()->values();

        return [
            'profiles' => $profiles->count(),
            'upstream_requests' => $requests,
            'upstream_responses_by_status' => $byStatus,
            'reported_successful_refreshes' => $reportedSuccesses,
            'verified_successful_refreshes' => min($verifiedRefreshes, $correct),
            'attempts_per_verified_refresh' => $correct > 0 ? round($requests / $correct, 2) : null,
            'outcomes' => (clone $attempts)->selectRaw('outcome, count(*) as n')->groupBy('outcome')->pluck('n', 'outcome')->all(),
            'stored_correct_latest' => $correct,
            'stored_previous_valid_kept' => $profiles->filter(fn (Profile $p) => $p->revision === 10 && $p->likes === self::BASE_LIKES + (int) substr($p->username, -3))->count(),
            'stored_likes_zeroed' => $profiles->where('likes', 0)->count(),
            'profiles_with_final_failure' => $profiles->whereNotNull('last_failed_at')->count(),
            'max_oldest_waiting_age_seconds' => round(max(array_column($samples, "oldest_{$account->name}") ?: [0]), 1),
            'all_refreshes_finished_after_seconds' => $drainedAt,
            'successful_refreshes_per_2s' => $timeline,
            'first_attempt_queue_wait_ms' => [
                'p50' => $waits->isEmpty() ? null : $waits[(int) floor(($waits->count() - 1) * 0.5)],
                'max' => $waits->max(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function render(array $report): void
    {
        $rows = [];
        $keys = ['upstream_requests', 'reported_successful_refreshes', 'verified_successful_refreshes', 'attempts_per_verified_refresh',
            'stored_correct_latest', 'stored_previous_valid_kept', 'stored_likes_zeroed', 'profiles_with_final_failure',
            'max_oldest_waiting_age_seconds', 'all_refreshes_finished_after_seconds'];
        foreach ($keys as $key) {
            $rows[] = [$key, json_encode($report['accounts']['wl-busy'][$key]), json_encode($report['accounts']['wl-calm'][$key])];
        }
        $rows[] = ['upstream_responses_by_status', json_encode($report['accounts']['wl-busy']['upstream_responses_by_status']), json_encode($report['accounts']['wl-calm']['upstream_responses_by_status'])];
        $rows[] = ['first_attempt_queue_wait_ms', json_encode($report['accounts']['wl-busy']['first_attempt_queue_wait_ms']), json_encode($report['accounts']['wl-calm']['first_attempt_queue_wait_ms'])];
        $rows[] = ['successful_refreshes_per_2s', json_encode($report['accounts']['wl-busy']['successful_refreshes_per_2s']), json_encode($report['accounts']['wl-calm']['successful_refreshes_per_2s'])];
        $rows[] = ['outcomes', json_encode($report['accounts']['wl-busy']['outcomes']), json_encode($report['accounts']['wl-calm']['outcomes'])];

        $this->table(['metric ('.$report['handler'].')', 'wl-busy', 'wl-calm'], $rows);
        $this->line(sprintf('elapsed %.1fs, max oldest waiting job age %.1fs, duplicate dispatches suppressed %d',
            $report['elapsed_seconds'], $report['max_oldest_waiting_job_age_seconds'], $report['duplicate_dispatches_suppressed']));
    }
}
