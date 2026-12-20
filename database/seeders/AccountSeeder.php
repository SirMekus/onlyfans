<?php

namespace Database\Seeders;

use App\Models\Account;
use Illuminate\Database\Seeder;

/**
 * Stores the OnlyFansAPI keys from .env as accounts (encrypted by the model cast).
 * Safe to run again: it updates the key of an existing account, so it is also how
 * a changed key gets from .env into the database.
 */
class AccountSeeder extends Seeder
{
    public function run(): void
    {
        foreach ((array) config('services.fans.seed_accounts') as $name => $apiKey) {
            if (blank($apiKey)) {
                $this->command?->warn("Account \"{$name}\" skipped: no API key set in .env.");

                continue;
            }

            Account::query()->updateOrCreate(['name' => $name], ['credentials' => ['api_key' => $apiKey]]);
        }
    }
}
