<?php

namespace App\Enum;

enum AttemptOutcome: string
{
    /** Valid response with a newer revision; stored. */
    case Succeeded = 'succeeded';
    /** Valid response with the revision already stored; confirms data is current. */
    case Unchanged = 'unchanged';
    /** Valid response older than stored data (arrived late); ignored. */
    case StaleIgnored = 'stale_ignored';
    case RateLimited = 'rate_limited';
    case ServerError = 'server_error';
    case Timeout = 'timeout';
    case InvalidResponse = 'invalid_response';
    case PermanentFailure = 'permanent_failure';
    /** A replayed/duplicate job for a refresh that had already finished. No upstream call. */
    case DuplicateSkipped = 'duplicate_skipped';

    public function isSuccessfulRefresh(): bool
    {
        return $this === self::Succeeded || $this === self::Unchanged;
    }

    public function isRetryable(): bool
    {
        return in_array($this, [self::RateLimited, self::ServerError, self::Timeout], true);
    }

    /** Whether this outcome represents a real upstream HTTP attempt. */
    public function isUpstreamAttempt(): bool
    {
        return $this !== self::DuplicateSkipped;
    }

    /** Whether the refresh is over after this outcome. */
    public function isTerminal(): bool
    {
        return ! $this->isRetryable();
    }

    /**
     * @return list<string>
     */
    public static function terminalValues(): array
    {
        return array_values(array_map(
            fn (self $outcome) => $outcome->value,
            array_filter(self::cases(), fn (self $outcome) => $outcome->isTerminal() && $outcome->isUpstreamAttempt()),
        ));
    }
}
