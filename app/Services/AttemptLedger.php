<?php

namespace App\Services;

use App\Enum\AttemptOutcome;
use App\Models\Profile;
use App\Models\RefreshAttempt;

class AttemptLedger
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function record(Profile $profile, string $refreshId, string $handler, AttemptOutcome $outcome, array $attributes = []): RefreshAttempt
    {
        return RefreshAttempt::query()->create(array_merge([
            'refresh_id' => $refreshId,
            'profile_id' => $profile->getKey(),
            'account_id' => $profile->account_id,
            'handler' => $handler,
            'outcome' => $outcome,
            'attempt' => 0,
            'created_at' => now(),
        ], $attributes));
    }

    public function upstreamAttempts(string $refreshId): int
    {
        return RefreshAttempt::query()
            ->where('refresh_id', $refreshId)
            ->where('outcome', '!=', AttemptOutcome::DuplicateSkipped->value)
            ->count();
    }

    public function isFinished(string $refreshId): bool
    {
        return RefreshAttempt::query()
            ->where('refresh_id', $refreshId)
            ->whereIn('outcome', AttemptOutcome::terminalValues())
            ->exists();
    }
}
