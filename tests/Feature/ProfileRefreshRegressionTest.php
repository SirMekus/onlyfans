<?php

/*
| Regression suite for the incident. Handler-agnostic on purpose:
|   php artisan test tests/Feature/ProfileRefreshRegressionTest.php                       # fixed (v2) - passes
|   REFRESH_HANDLER=legacy php artisan test tests/Feature/ProfileRefreshRegressionTest.php # legacy - fails
*/

use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->profile = Profile::factory()->withValidData(likes: 120000, revision: 10)->create(['username' => 'madison420ivy'])->refresh();
    $this->lastSuccess = $this->profile->last_succeeded_at->toImmutable();
});

function expectLastValidProfileKept(Profile $profile, $lastSuccess): void
{
    expect($profile->likes)->toBe(120000)
        ->and($profile->revision)->toBe(10)
        ->and($profile->data['likes'])->toBe(120000)
        ->and($profile->last_succeeded_at->equalTo($lastSuccess))->toBeTrue('a failed attempt was counted as a successful refresh');
}

describe('response format', function () {
    it('accepts the new nested format (profile.likes)', function () {
        Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_rev11'))]);

        runRefresh($this->profile);

        expect($this->profile->likes)->toBe(121000)
            ->and($this->profile->revision)->toBe(11)
            ->and($this->profile->last_succeeded_at->gt($this->lastSuccess))->toBeTrue();
    });

    it('still accepts the old top-level format', function () {
        $this->profile->update(['revision' => 9, 'likes' => 119000]);
        Http::fake(['upstream.test/*' => Http::response(upstreamFixture('old_format_rev10'))]);

        runRefresh($this->profile);

        expect($this->profile->likes)->toBe(120000)->and($this->profile->revision)->toBe(10);
    });

    it('treats a missing likes field as invalid, not as zero', function () {
        Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_missing_likes'))]);

        runRefresh($this->profile);

        expectLastValidProfileKept($this->profile, $this->lastSuccess);
        expect($this->profile->last_failure_reason)->toBe('invalid_response');
    });

    it('stores an explicit numeric zero', function () {
        Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_zero_likes'))]);

        runRefresh($this->profile);

        expect($this->profile->likes)->toBe(0)->and($this->profile->revision)->toBe(12);
    });

    it('rejects negative and non-numeric likes', function (string $fixture) {
        Http::fake(['upstream.test/*' => Http::response(upstreamFixture($fixture))]);

        runRefresh($this->profile);

        expectLastValidProfileKept($this->profile, $this->lastSuccess);
    })->with(['new_format_negative_likes', 'new_format_string_likes', 'truncated']);
});

describe('failed requests', function () {
    it('keeps the last valid profile on 429 without Retry-After', function () {
        Http::fake(['upstream.test/*' => Http::response(upstreamFixture('rate_limited'), 429)]);

        runRefresh($this->profile);

        expectLastValidProfileKept($this->profile, $this->lastSuccess);
    });

    it('keeps the last valid profile on a 500 with an empty body', function () {
        Http::fake(['upstream.test/*' => Http::response('', 500)]);

        runRefresh($this->profile);

        expectLastValidProfileKept($this->profile, $this->lastSuccess);
    });

    it('keeps the last valid profile on a timeout', function () {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        runRefresh($this->profile);

        expectLastValidProfileKept($this->profile, $this->lastSuccess);
    });
});

describe('ordering and duplicates', function () {
    it('does not let an older revision that arrives last overwrite newer data', function () {
        Http::fakeSequence('upstream.test/*')
            ->push(upstreamFixture('new_format_rev11'))
            ->push(upstreamFixture('old_format_rev10'));

        runRefresh($this->profile);
        runRefresh($this->profile);

        expect($this->profile->likes)->toBe(121000)->and($this->profile->revision)->toBe(11);
    });

    it('processes a duplicate delivery of the same refresh only once', function () {
        Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_rev11'))]);

        runRefresh($this->profile, refreshId: 'refresh-1');
        runRefresh($this->profile, refreshId: 'refresh-1');

        Http::assertSentCount(1);
        expect(Profile::query()->where('username', 'madison420ivy')->count())->toBe(1)
            ->and(RefreshAttempt::query()->where('refresh_id', 'refresh-1')->whereIn('outcome', ['succeeded', 'unchanged'])->count())->toBe(1);
    });
});
