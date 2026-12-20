<?php

namespace App\Services;

use App\Data\Classification;
use App\Data\FetchResult;
use App\Enum\AttemptOutcome;
use App\Exceptions\InvalidProfileResponse;
use App\Helpers\ProfilePayloadParser;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Maps one upstream attempt to an outcome. Only a 200 with a body that passes
 * validation can ever produce a profile to store.
 */
class ResponseClassifier
{
    public const RATE_LIMIT_WINDOW_SECONDS = 60;

    public function __construct(private ProfilePayloadParser $parser) {}

    public function classify(FetchResult $result, string $username): Classification
    {
        if ($result->transportError !== null) {
            return match ($result->transportError) {
                'response_too_large' => new Classification(AttemptOutcome::InvalidResponse, null, 'response too large'),
                'missing_api_key' => new Classification(AttemptOutcome::PermanentFailure, null, 'account has no API key'),
                default => new Classification(AttemptOutcome::Timeout, null, $result->transportError),
            };
        }

        $status = (int) $result->status;

        return match (true) {
            $status === 429 => $this->rateLimited($result),
            $status === 408 => new Classification(AttemptOutcome::Timeout, $status, 'upstream request timeout'),
            $status >= 500 => new Classification(
                AttemptOutcome::ServerError,
                $status,
                trim($result->body) === '' ? 'server error, empty body' : 'server error',
            ),
            $status === 401, $status === 403 => new Classification(AttemptOutcome::PermanentFailure, $status, 'API key not authorized upstream'),
            $status === 402 => new Classification(AttemptOutcome::PermanentFailure, $status, 'out of API credits'),
            $status === 404, $status === 410 => new Classification(AttemptOutcome::PermanentFailure, $status, 'profile not found upstream'),
            $status >= 400 => new Classification(AttemptOutcome::PermanentFailure, $status, 'client error'),
            $status !== 200 => new Classification(AttemptOutcome::InvalidResponse, $status, 'unexpected status'),
            default => $this->parse($result, $username),
        };
    }

    /**
     * OnlyFansAPI documents no Retry-After; its limits are per minute. When the
     * minute quota is reported as spent, wait out a full window instead of
     * guessing with backoff.
     */
    private function rateLimited(FetchResult $result): Classification
    {
        $retryAfter = $this->retryAfter($result->header('retry-after'));
        $message = $retryAfter === null ? 'rate limited, no Retry-After' : 'rate limited';

        if ($retryAfter === null && $result->header('x-rate-limit-remaining-minute') === '0') {
            $retryAfter = self::RATE_LIMIT_WINDOW_SECONDS;
            $message = 'rate limited, minute quota spent';
        }

        return new Classification(AttemptOutcome::RateLimited, 429, $message, retryAfterSeconds: $retryAfter);
    }

    private function parse(FetchResult $result, string $username): Classification
    {
        try {
            $profile = $this->parser->parse($result->body, $username, $this->responseTime($result));
        } catch (InvalidProfileResponse $exception) {
            return new Classification(AttemptOutcome::InvalidResponse, 200, $exception->getMessage());
        }

        return new Classification(AttemptOutcome::Succeeded, 200, 'valid '.$profile->format.' response', $profile);
    }

    /**
     * Unix time the upstream produced the response (Date header), falling back to now.
     */
    private function responseTime(FetchResult $result): int
    {
        try {
            return CarbonImmutable::parse((string) $result->header('date'))->getTimestamp();
        } catch (Throwable) {
            return now()->getTimestamp();
        }
    }

    private function retryAfter(?string $header): ?int
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        if (ctype_digit(trim($header))) {
            return (int) trim($header);
        }

        try {
            return max(0, (int) round(now()->diffInSeconds(CarbonImmutable::parse($header), false)));
        } catch (Throwable) {
            return null;
        }
    }
}
