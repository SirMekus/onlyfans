<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Profile;

class ProfileRegistry
{
    /**
     * Idempotent under concurrency: relies on the unique username index and
     * createOrFirst(), which catches the unique violation and re-reads the winner.
     */
    public function register(Account $account, string $username): Profile
    {
        return Profile::query()->createOrFirst(
            ['username' => Profile::normalizeUsername($username)],
            ['account_id' => $account->getKey()],
        );
    }
}
