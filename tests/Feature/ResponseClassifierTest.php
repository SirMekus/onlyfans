<?php

use App\Data\FetchResult;
use App\Services\ResponseClassifier;

function result(?int $status, string $body = '', array $headers = [], ?string $transportError = null): FetchResult
{
    return new FetchResult($status, $body, $headers, 10, $transportError);
}

it('maps statuses and transport errors to outcomes', function (FetchResult $result, string $outcome) {
    expect(app(ResponseClassifier::class)->classify($result, 'madison420ivy')->outcome->value)->toBe($outcome);
})->with([
    '200 valid' => [fn () => result(200, upstreamFixture('new_format_rev11')), 'succeeded'],
    '200 invalid' => [fn () => result(200, upstreamFixture('new_format_missing_likes')), 'invalid_response'],
    '429' => [fn () => result(429), 'rate_limited'],
    '500 empty' => [fn () => result(500), 'server_error'],
    '503' => [fn () => result(503, 'busy'), 'server_error'],
    '408' => [fn () => result(408), 'timeout'],
    'timeout' => [fn () => result(null, transportError: 'timeout'), 'timeout'],
    'connection' => [fn () => result(null, transportError: 'connection_error'), 'timeout'],
    'too large' => [fn () => result(null, transportError: 'response_too_large'), 'invalid_response'],
    '200 live shape' => [fn () => result(200, upstreamFixture('fansapi_live_profile')), 'succeeded'],
    '401 bad key' => [fn () => result(401, '{"error":"Unauthorized."}'), 'permanent_failure'],
    '402 out of credits' => [fn () => result(402), 'permanent_failure'],
    '404 unknown user' => [fn () => result(404, upstreamFixture('not_found')), 'permanent_failure'],
    '403' => [fn () => result(403), 'permanent_failure'],
    '410' => [fn () => result(410), 'permanent_failure'],
    '302' => [fn () => result(302), 'invalid_response'],
]);

it('parses Retry-After as seconds or as an HTTP date', function () {
    $classifier = app(ResponseClassifier::class);
    $this->freezeSecond();

    expect($classifier->classify(result(429, headers: ['retry-after' => '12']), 'x')->retryAfterSeconds)->toBe(12)
        ->and($classifier->classify(result(429, headers: ['retry-after' => now()->addSeconds(30)->toRfc7231String()]), 'x')->retryAfterSeconds)->toBe(30)
        ->and($classifier->classify(result(429, headers: ['retry-after' => now()->subMinute()->toRfc7231String()]), 'x')->retryAfterSeconds)->toBe(0)
        ->and($classifier->classify(result(429, headers: ['retry-after' => 'garbage']), 'x')->retryAfterSeconds)->toBeNull()
        ->and($classifier->classify(result(429), 'x')->retryAfterSeconds)->toBeNull();
});

it('waits out the minute window when the rate-limit headers say the quota is spent', function () {
    $classification = app(ResponseClassifier::class)->classify(result(429, headers: ['x-rate-limit-remaining-minute' => '0']), 'x');

    expect($classification->retryAfterSeconds)->toBe(ResponseClassifier::RATE_LIMIT_WINDOW_SECONDS)
        ->and($classification->message)->toBe('rate limited, minute quota spent');
});

it('uses the Date header as the revision of an uncached response', function () {
    $body = json_encode(['data' => ['username' => 'madison420ivy', 'favoritedCount' => 617367], '_meta' => ['_cache' => ['is_cached' => false]]]);

    $classification = app(ResponseClassifier::class)->classify(result(200, $body, ['date' => 'Fri, 18 Dec 2026 10:49:42 GMT']), 'madison420ivy');

    expect($classification->profile->revision)->toBe(strtotime('2026-12-18 10:49:42 UTC'));
});
