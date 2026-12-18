<?php

namespace App\Console\Commands;

use App\Services\RefreshDispatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:schedule-refreshes {--limit= : stop after queueing this many}')]
#[Description('Queue refreshes for profiles that are due (24h above 100k likes, 72h otherwise) and not already pending')]
class ScheduleRefreshes extends Command
{
    public function handle(RefreshDispatcher $dispatcher): int
    {
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $count = $dispatcher->dispatchDue($limit);

        $this->info("Queued {$count} refresh(es).");

        return self::SUCCESS;
    }
}
