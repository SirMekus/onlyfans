<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\RefreshDispatcher;
use App\Support\FakeUpstream;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;

#[Signature('workload:crash {--timeout=120 : seconds to wait for redelivery}')]
#[Description('Kill a Horizon worker right after the profile write (before ack), watch redelivery, then replay the finished job')]
class CrashWorkload extends Command
{
    public function handle(RefreshDispatcher $dispatcher, FakeUpstream $upstream): int
    {
        if (! config('refresh.chaos_enabled')) {
            $this->error('Set REFRESH_CHAOS_ENABLED=true (and restart Horizon) to allow fault injection.');

            return self::FAILURE;
        }
        if (app(MasterSupervisorRepository::class)->all() === []) {
            $this->error('Horizon is not running.');

            return self::FAILURE;
        }

        $upstream->reset();
        Account::query()->where('name', 'wl-crash')->get()->each->delete();
        $account = Account::query()->create([
            'name' => 'wl-crash',
            'credentials' => ['api_key' => 'wl-crash'],
        ]);
        $upstream->configureAccount('wl-crash', []);
        $profile = Profile::query()->create([
            'account_id' => $account->id, 'username' => 'wl-crash-001', 'likes' => 120000, 'revision' => 10,
            'last_succeeded_at' => now()->subDays(2),
        ]);
        $upstream->setProfile('wl-crash-001', 'nested_profile', 121000, 11);

        Cache::put("chaos:crash-after-write:{$profile->id}", true, 300);
        $runTag = 'crash-'.now()->format('Ymd-His');
        $refreshId = $dispatcher->dispatch($profile, $runTag, 'v2');
        $this->info("Dispatched refresh {$refreshId}; the first worker to run it will SIGKILL itself after writing. retry_after=".config('queue.connections.redis.retry_after').'s');

        $startedAt = microtime(true);
        $rows = [];
        $last = null;
        while (microtime(true) - $startedAt < (int) $this->option('timeout')) {
            $profile->refresh();
            $state = [
                sprintf('%.1f', microtime(true) - $startedAt),
                $profile->likes, $profile->revision,
                $profile->pending_refresh_id ? 'pending' : 'done',
                RefreshAttempt::query()->where('refresh_id', $refreshId)->pluck('outcome')->map->value->implode(','),
                json_encode($upstream->counters()),
            ];
            if ($state[1] !== ($last[1] ?? null) || array_slice($state, 2) !== array_slice($last ?? [], 2)) {
                $rows[] = $state;
                $this->line(implode("\t", $state));
                $last = $state;
            }
            if ($profile->pending_refresh_id === null) {
                break;
            }
            usleep(500_000);
        }
        $this->table(['t(s)', 'likes', 'revision', 'refresh', 'ledger outcomes', 'upstream requests'], $rows);

        $this->info('Replaying the finished job (same refresh id) as if the queue delivered it again...');
        $before = $upstream->counters();
        dispatch((new RefreshProfile($profile->id, $refreshId, $runTag))->onQueue(config('refresh.queue')));
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline && RefreshAttempt::query()->where('refresh_id', $refreshId)->where('outcome', 'duplicate_skipped')->doesntExist()) {
            usleep(250_000);
        }

        $profile->refresh();
        $this->table(['check', 'value'], [
            ['profiles named wl-crash-001', Profile::query()->where('username', 'wl-crash-001')->count()],
            ['final likes / revision', "{$profile->likes} / {$profile->revision}"],
            ['ledger outcomes', RefreshAttempt::query()->where('refresh_id', $refreshId)->orderBy('id')->pluck('outcome')->map->value->implode(', ')],
            ['upstream requests before replay', json_encode($before)],
            ['upstream requests after replay', json_encode($upstream->counters())],
        ]);

        return self::SUCCESS;
    }
}
