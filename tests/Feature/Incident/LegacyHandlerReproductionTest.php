<?php

/*
| Incident reproduction: records what the ORIGINAL handler/job does.
| These tests assert the broken behaviour on purpose and pass against the legacy
| code. The same scenarios against the fixed job live in ProfileRefreshRegressionTest
| (run that file with REFRESH_HANDLER=legacy to see it fail).
*/

use App\Helpers\LegacyProfileHandler;
use App\Models\Profile;
use App\Services\ProfileStore;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->profile = Profile::factory()->withValidData(likes: 120000, revision: 10)->create(['username' => 'madison420ivy'])->refresh();
    $this->lastSuccess = $this->profile->last_succeeded_at;
});

it('reads the new nested format as likes = 0 and calls it a success', function () {
    Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_rev11'))]);

    runRefresh($this->profile, handler: 'legacy');

    expect($this->profile->likes)->toBe(0)
        ->and($this->profile->revision)->toBe(11)
        ->and($this->profile->last_succeeded_at->gt($this->lastSuccess))->toBeTrue()
        ->and($this->profile->attempts()->first()->outcome->value)->toBe('succeeded');
})->group('incident');

it('overwrites likes with 0 on a 429 without Retry-After and calls it a success', function () {
    Http::fake(['upstream.test/*' => Http::response(upstreamFixture('rate_limited'), 429)]);

    runRefresh($this->profile, handler: 'legacy');

    expect($this->profile->likes)->toBe(0)
        ->and($this->profile->revision)->toBe(10)
        ->and($this->profile->last_succeeded_at->gt($this->lastSuccess))->toBeTrue();
    // Http::retry(3, 1000) also blocked the worker for ~2s per job while retrying.
    Http::assertSentCount(3);
})->group('incident');

it('overwrites likes with 0 on an empty-body 500 and calls it a success', function () {
    Http::fake(['upstream.test/*' => Http::response('', 500)]);

    runRefresh($this->profile, handler: 'legacy');

    expect($this->profile->likes)->toBe(0)
        ->and($this->profile->data)->toBe([])
        ->and($this->profile->attempts()->first()->http_status)->toBe(500)
        ->and($this->profile->attempts()->first()->outcome->value)->toBe('succeeded');
})->group('incident');

it('lets an older revision that arrives last overwrite newer data', function () {
    Http::fakeSequence('upstream.test/*')
        ->push(json_encode(['data' => ['revision' => 11, 'likes' => 121000]]))
        ->push(upstreamFixture('old_format_rev10'));

    runRefresh($this->profile, handler: 'legacy');
    expect($this->profile->likes)->toBe(121000)->and($this->profile->revision)->toBe(11);

    runRefresh($this->profile, handler: 'legacy');
    expect($this->profile->likes)->toBe(120000)->and($this->profile->revision)->toBe(10);
})->group('incident');

it('calls the upstream again for every duplicate delivery', function () {
    Http::fake(['upstream.test/*' => Http::response(upstreamFixture('old_format_rev10'))]);

    runRefresh($this->profile, refreshId: 'same-refresh', handler: 'legacy');
    runRefresh($this->profile, refreshId: 'same-refresh', handler: 'legacy');

    Http::assertSentCount(2);
    expect($this->profile->attempts()->count())->toBe(2);
})->group('incident');

it('parses the new format into a profile with likes 0 and nothing else it could not find', function () {
    $parsed = app(LegacyProfileHandler::class)->parse(new Response(new Psr7Response(200, [], upstreamFixture('new_format_rev11'))));

    expect($parsed->likes)->toBe(0)
        ->and($parsed->revision)->toBe(11)
        ->and($parsed->name)->toBeNull()
        ->and($parsed->upstreamId)->toBeNull();
})->group('incident');

it('parses an error body into a profile with likes 0 and no revision', function () {
    $parsed = app(LegacyProfileHandler::class)->parse(new Response(new Psr7Response(429, [], upstreamFixture('rate_limited'))));

    expect($parsed->likes)->toBe(0)->and($parsed->revision)->toBeNull()->and($parsed->data)->toBe([]);
})->group('incident');

it('cannot get a profile without a revision past ProfileStore', function () {
    $parsed = app(LegacyProfileHandler::class)->parse(new Response(new Psr7Response(500, [], '')));

    expect(fn () => app(ProfileStore::class)->accept($this->profile, $parsed))->toThrow(LogicException::class);
    expect($this->profile->refresh()->likes)->toBe(120000);
})->group('incident');
