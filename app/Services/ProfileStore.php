<?php

namespace App\Services;

use App\Data\ParsedProfile;
use App\Enum\AttemptOutcome;
use App\Models\Profile;
use LogicException;

/**
 * All writes to a profile's refresh state. Data columns are only ever written by
 * accept(), and only through a revision-guarded UPDATE, so a late or duplicate
 * response can never overwrite newer data regardless of which worker finishes last.
 */
class ProfileStore
{
    public function __construct(private RefreshSchedule $schedule) {}

    public function accept(Profile $profile, ParsedProfile $parsed): AttemptOutcome
    {
        if ($parsed->revision === null) {
            throw new LogicException('ProfileStore only accepts a profile with a revision.');
        }

        $now = now();
        $success = [
            'last_attempted_at' => $now,
            'last_succeeded_at' => $now,
            'consecutive_failures' => 0,
            'next_refresh_at' => $this->schedule->nextAfterSuccess($parsed->likes, $now),
            'updated_at' => $now,
        ];

        $updated = Profile::query()
            ->whereKey($profile->getKey())
            ->where(fn ($query) => $query->whereNull('revision')->orWhere('revision', '<', $parsed->revision))
            ->update($parsed->toProfileAttributes() + $success);

        if ($updated === 1) {
            return AttemptOutcome::Succeeded;
        }

        $storedRevision = Profile::query()->whereKey($profile->getKey())->value('revision');

        if ((int) $storedRevision === $parsed->revision) {
            Profile::query()->whereKey($profile->getKey())->update($success);

            return AttemptOutcome::Unchanged;
        }

        Profile::query()->whereKey($profile->getKey())->update(['last_attempted_at' => $now, 'updated_at' => $now]);

        return AttemptOutcome::StaleIgnored;
    }

    /**
     * Record a non-final failed attempt: only the attempt time changes.
     */
    public function attempted(Profile $profile): void
    {
        Profile::query()->whereKey($profile->getKey())->update(['last_attempted_at' => now()]);
    }

    /**
     * The refresh has given up. Data columns are left untouched on purpose.
     */
    public function failed(Profile $profile, AttemptOutcome $outcome, string $message, ?int $httpStatus): void
    {
        $profile->refresh();
        $failures = $profile->consecutive_failures + 1;

        Profile::query()->whereKey($profile->getKey())->update([
            'last_attempted_at' => now(),
            'last_failed_at' => now(),
            'last_failure_reason' => $outcome->value,
            'last_failure_message' => mb_substr($message, 0, 1000),
            'last_failure_status' => $httpStatus,
            'consecutive_failures' => $failures,
            'next_refresh_at' => $this->schedule->nextAfterFailure($profile->likes, $failures),
            'updated_at' => now(),
        ]);
    }

    /**
     * Clear the pending marker, but only if it still belongs to this refresh.
     */
    public function finish(Profile $profile, string $refreshId): void
    {
        Profile::query()
            ->whereKey($profile->getKey())
            ->where('pending_refresh_id', $refreshId)
            ->update(['pending_refresh_id' => null, 'refresh_queued_at' => null]);
    }
}
