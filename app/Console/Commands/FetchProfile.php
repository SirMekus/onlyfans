<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Services\ProfileRegistry;
use App\Services\RefreshDispatcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:fetch {username : e.g. madison420ivy or onlyfans.com/madison420ivy} {--account=default : name of an existing account (API key) to fetch through} {--sync : run the refresh in this process instead of queueing it}')]
#[Description('Register a profile (idempotently) and queue a refresh for it')]
class FetchProfile extends Command
{
    public function handle(ProfileRegistry $registry, RefreshDispatcher $dispatcher): int
    {
        $username = basename(rtrim((string) $this->argument('username'), '/'));
        $account = Account::query()->firstWhere('name', (string) $this->option('account'));
        if ($account === null) {
            $this->error("Account \"{$this->option('account')}\" does not exist. Set its key in .env and run: php artisan db:seed");

            return self::FAILURE;
        }

        $profile = $registry->register($account, $username);

        if ($this->option('sync')) {
            config(['queue.default' => 'sync']);
        }

        $refreshId = $dispatcher->dispatch($profile);
        if ($refreshId === null) {
            $this->warn("A refresh for {$profile->username} is already pending.");

            return self::SUCCESS;
        }

        $this->info("Refresh {$refreshId} ".($this->option('sync') ? 'ran' : 'queued')." for {$profile->username} via account {$account->name}.");

        if ($this->option('sync')) {
            $profile->refresh();
            $attempt = $profile->attempts()->latest('id')->first();
            $this->table(['field', 'value'], [
                ['outcome', $attempt?->outcome->value ?? '—'],
                ['http_status', $attempt?->http_status ?? '—'],
                ['detail', $attempt?->message ?? '—'],
                ['likes', $profile->likes ?? '—'],
                ['revision', $profile->revision ?? '—'],
                ['last_succeeded_at', $profile->last_succeeded_at ?? '—'],
                ['last_failure', $profile->last_failure_reason ?? '—'],
            ]);
        }

        return self::SUCCESS;
    }
}
