<?php

use App\Exceptions\InvalidProfileResponse;
use App\Helpers\ProfilePayloadParser;

beforeEach(fn () => $this->parser = new ProfilePayloadParser);

it('parses the old format inside the data envelope', function () {
    $parsed = $this->parser->parse(upstreamFixture('old_format_rev10'), 'madison420ivy');

    expect($parsed->likes)->toBe(120000)->and($parsed->revision)->toBe(10)
        ->and($parsed->format)->toBe('top_level')->and($parsed->name)->toBe('Madison Ivy');
});

it('parses the new nested format inside the data envelope', function () {
    $parsed = $this->parser->parse(upstreamFixture('new_format_rev11'), 'madison420ivy');

    expect($parsed->likes)->toBe(121000)->and($parsed->revision)->toBe(11)
        ->and($parsed->format)->toBe('nested_profile')->and($parsed->postsCount)->toBe(1201);
});

it('parses the live OnlyFansAPI profile shape, using cached_at as the revision', function () {
    $parsed = $this->parser->parse(upstreamFixture('fansapi_live_profile'), 'madison420ivy');

    expect($parsed->likes)->toBe(617367)
        ->and($parsed->revision)->toBe(strtotime('2026-12-18T08:44:35+00:00'))
        ->and($parsed->upstreamId)->toBe(5140520)
        ->and($parsed->postsCount)->toBe(184)
        ->and($parsed->subscribersCount)->toBeNull()
        ->and($parsed->data)->toHaveKey('favoritedCount')->not->toHaveKey('_meta');
});

it('uses the response time as the revision for an uncached response', function () {
    $body = json_encode(['data' => ['username' => 'madison420ivy', 'favoritedCount' => 5], '_meta' => ['_cache' => ['is_cached' => false]]]);

    expect($this->parser->parse($body, 'madison420ivy', observedAt: 1_800_000_000)->revision)->toBe(1_800_000_000);
});

it('prefers an explicit revision over the snapshot time', function () {
    $body = json_encode(['data' => ['revision' => 11, 'likes' => 5], '_meta' => ['_cache' => ['cached_at' => '2026-12-18T08:44:35+00:00']]]);

    expect($this->parser->parse($body, 'madison420ivy', observedAt: 1_800_000_000)->revision)->toBe(11);
});

it('accepts an explicit zero', function () {
    expect($this->parser->parse(upstreamFixture('new_format_zero_likes'), 'madison420ivy')->likes)->toBe(0);
});

it('rejects invalid bodies', function (string $body, string $reason) {
    expect(fn () => $this->parser->parse($body, 'madison420ivy'))
        ->toThrow(InvalidProfileResponse::class, $reason);
})->with([
    'empty body' => ['', 'empty body'],
    'truncated JSON' => [upstreamFixture('truncated'), 'malformed JSON'],
    'JSON list' => ['[1,2]', 'not a JSON object'],
    'error body' => [upstreamFixture('rate_limited'), 'likes is missing'],
    'not found body' => [upstreamFixture('not_found'), 'likes is missing'],
    'data not an object' => ['{"data":"x","_meta":{}}', '"data" is not an object'],
    'bad cached_at' => ['{"data":{"likes":3},"_meta":{"_cache":{"cached_at":"not a date"}}}', 'cached_at is not a valid timestamp'],
    'envelope without any revision source' => ['{"data":{"likes":3},"_meta":{}}', 'revision is missing'],
    'missing likes' => [upstreamFixture('new_format_missing_likes'), 'likes is missing'],
    'negative likes' => [upstreamFixture('new_format_negative_likes'), 'likes is negative'],
    'string likes' => [upstreamFixture('new_format_string_likes'), 'likes is not an integer (string)'],
    'float likes' => ['{"revision":3,"likes":1.5}', 'likes is not an integer (float)'],
    'null likes' => ['{"revision":3,"likes":null}', 'likes is not an integer (null)'],
    'profile not an object' => ['{"revision":3,"profile":"x"}', '"profile" is not an object'],
    'missing revision' => ['{"likes":3}', 'revision is missing'],
    'zero revision' => ['{"revision":0,"likes":3}', 'revision is missing'],
    'wrong profile' => [upstreamFixture('new_format_wrong_user'), 'username in response does not match'],
]);
