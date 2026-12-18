<?php

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\AccountGate;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->account = Account::factory()->create(['max_concurrency' => 2]);
    $this->profile = Profile::factory()->withValidData()->for($this->account)->create(['username' => 'madison420ivy'])->refresh();
});

it('releases a rate-limited attempt with a randomized delay and cools the whole account down', function () {
    Http::fake(['upstream.test/*' => Http::response(upstreamFixture('rate_limited'), 429)]);

    $job = runRefresh($this->profile);

    $job->assertReleased();
    expect(app(AccountGate::class)->cooldownRemaining($this->account))->toBeGreaterThanOrEqual(1)
        ->and($this->profile->pending_refresh_id)->not->toBeNull()
        ->and($this->profile->last_attempted_at->gt($this->profile->last_succeeded_at))->toBeTrue()
        ->and($this->profile->attempts()->sole()->outcome->value)->toBe('rate_limited');
});

it('honours Retry-After when the upstream sends it', function () {
    Http::fake(['upstream.test/*' => Http::response('', 429, ['Retry-After' => '40'])]);

    runRefresh($this->profile)->assertReleased();

    expect(app(AccountGate::class)->cooldownRemaining($this->account))->toBeGreaterThanOrEqual(39)->toBeLessThanOrEqual(40);
});

it('defers without calling the upstream while the account is cooling down, and leaves other accounts alone', function () {
    app(AccountGate::class)->rateLimited($this->account, 30);
    $other = Profile::factory()->withValidData()->create(['username' => 'calm-profile'])->refresh();
    Http::fake(['upstream.test/*' => Http::response(json_encode(['revision' => 11, 'profile' => ['username' => 'calm-profile', 'likes' => 5]]))]);

    runRefresh($this->profile)->assertReleased();
    Http::assertNothingSent();
    expect(RefreshAttempt::query()->count())->toBe(0);

    runRefresh($other)->assertNotReleased();
    Http::assertSentCount(1);
    expect($other->likes)->toBe(5);
});

it('caps concurrent upstream calls per account', function () {
    $gate = app(AccountGate::class);
    $held = [$gate->acquireSlot($this->account), $gate->acquireSlot($this->account)];
    Http::fake();

    runRefresh($this->profile)->assertReleased();

    Http::assertNothingSent();
    collect($held)->each->release();
});

it('gives up after max_upstream_attempts and records a distinguishable failure', function () {
    config(['refresh.max_upstream_attempts' => 3]);
    Http::fake(['upstream.test/*' => Http::response('', 503)]);

    runRefresh($this->profile, 'r-1')->assertReleased();
    runRefresh($this->profile, 'r-1')->assertReleased();
    $last = runRefresh($this->profile, 'r-1');
    $last->assertNotReleased();

    expect(RefreshAttempt::query()->where('refresh_id', 'r-1')->pluck('attempt')->all())->toBe([1, 2, 3])
        ->and($this->profile->pending_refresh_id)->toBeNull()
        ->and($this->profile->likes)->toBe(120000)
        ->and($this->profile->consecutive_failures)->toBe(1)
        ->and($this->profile->last_failure_reason)->toBe('server_error')
        ->and($this->profile->last_failure_status)->toBe(503)
        ->and($this->profile->last_failed_at)->not->toBeNull()
        ->and($this->profile->last_succeeded_at->lt($this->profile->last_failed_at))->toBeTrue()
        ->and($this->profile->next_refresh_at->diffInMinutes(now(), true))->toBeBetween(14, 16);

    // A replay of the exhausted refresh does not call the upstream again.
    runRefresh($this->profile, 'r-1');
    Http::assertSentCount(3);
});

it('does not retry permanent failures', function (int $status, string $detail) {
    Http::fake(['upstream.test/*' => Http::response('{}', $status)]);

    runRefresh($this->profile)->assertNotReleased();

    expect($this->profile->last_failure_reason)->toBe('permanent_failure')
        ->and($this->profile->last_failure_message)->toBe($detail)
        ->and($this->profile->pending_refresh_id)->toBeNull()
        ->and($this->profile->likes)->toBe(120000);
})->with([[404, 'profile not found upstream'], [401, 'API key not authorized upstream'], [402, 'out of API credits']]);

it('is idempotent when replayed after its database write but before acknowledgement', function () {
    // Simulate a worker that wrote revision 11 then died before recording the attempt.
    $this->profile->update(['likes' => 121000, 'revision' => 11]);
    Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_rev11'))]);

    runRefresh($this->profile, 'r-crash');

    expect($this->profile->likes)->toBe(121000)
        ->and($this->profile->revision)->toBe(11)
        ->and($this->profile->pending_refresh_id)->toBeNull()
        ->and(RefreshAttempt::query()->where('refresh_id', 'r-crash')->sole()->outcome->value)->toBe('unchanged')
        ->and(Profile::query()->count())->toBe(1);
});

it('keeps last attempt, last success and last failure separate', function () {
    Http::fakeSequence('upstream.test/*')
        ->push(upstreamFixture('new_format_rev11'))
        ->push(upstreamFixture('new_format_missing_likes'));

    runRefresh($this->profile);
    $successAt = $this->profile->last_succeeded_at;
    $this->travel(5)->minutes();
    runRefresh($this->profile);

    expect($this->profile->last_succeeded_at->equalTo($successAt))->toBeTrue()
        ->and($this->profile->last_failed_at->gt($successAt))->toBeTrue()
        ->and($this->profile->last_attempted_at->equalTo($this->profile->last_failed_at))->toBeTrue()
        ->and($this->profile->last_failure_message)->toBe('likes is missing')
        ->and($this->profile->likes)->toBe(121000);
});

it('clears the pending marker when the worker gives up on the job', function () {
    Profile::query()->whereKey($this->profile->id)->update(['pending_refresh_id' => 'r-9', 'refresh_queued_at' => now()]);

    (new RefreshProfile($this->profile->id, 'r-9'))->failed(new RuntimeException('timed out'));

    expect($this->profile->refresh()->pending_refresh_id)->toBeNull()
        ->and($this->profile->last_failure_reason)->toBe('timeout');
});

it('sends the account API key as a Bearer token and never logs it', function () {
    $this->account->update(['credentials' => ['api_key' => 'ofapi_super-secret-key']]);
    Http::fake(['upstream.test/*' => Http::response('', 500)]);
    $logged = [];
    Log::listen(function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context + Context::all());
    });

    runRefresh($this->profile);

    Http::assertSent(fn ($request) => $request->header('Authorization') === ['Bearer ofapi_super-secret-key']
        && $request->url() === 'https://upstream.test/api/profiles/madison420ivy');
    expect(implode("\n", $logged))->toContain('refresh.retry_scheduled')->not->toContain('super-secret-key');
    expect(Cache::get('account-gate:'.$this->account->id.':cooldown_until'))->toBeNull();
});

it('paces an account to its requests_per_second without calling the upstream early', function () {
    $this->account->update(['requests_per_second' => 1]);
    $second = Profile::factory()->withValidData()->for($this->account)->create(['username' => 'second-profile']);
    Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_rev11'))]);

    runRefresh($this->profile)->assertNotReleased();
    runRefresh($second)->assertReleased();

    Http::assertSentCount(1);
});

it('grows the rate-limit backoff once per cooldown episode, not once per concurrent 429', function () {
    $gate = app(AccountGate::class);

    $gate->rateLimited($this->account, null);
    $gate->rateLimited($this->account, null);
    $gate->rateLimited($this->account, null);

    expect($gate->streak($this->account))->toBe(1);
});

it('falls back to the default FANS_KEY and can bypass the API cache', function () {
    $this->account->update(['credentials' => null]);
    config(['upstream.fresh' => true]);
    Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_rev11'))]);

    runRefresh($this->profile);

    Http::assertSent(fn ($request) => $request->header('Authorization') === ['Bearer test-default-key']
        && $request->url() === 'https://upstream.test/api/profiles/madison420ivy?fresh=true');
});

it('pauses the account for the minute window when a success reports the quota spent', function () {
    Http::fake(['upstream.test/*' => Http::response(upstreamFixture('new_format_rev11'), 200, ['x-rate-limit-remaining-minute' => '0'])]);

    runRefresh($this->profile)->assertNotReleased();

    expect($this->profile->likes)->toBe(121000)
        ->and(app(AccountGate::class)->cooldownRemaining($this->account))->toBeGreaterThan(55)
        ->and(app(AccountGate::class)->streak($this->account))->toBe(0);
});
