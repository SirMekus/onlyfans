<?php

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use App\Services\RefreshDispatcher;
use App\Services\RefreshSchedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('puts profiles above 100,000 likes on 24h and everything else on 72h', function (?int $likes, int $hours) {
    expect(app(RefreshSchedule::class)->intervalHours($likes))->toBe($hours);
})->with([
    'above threshold' => [100001, 24],
    'exactly 100,000' => [100000, 72],
    'below' => [99999, 72],
    'explicit zero' => [0, 72],
    'never fetched' => [null, 72],
]);

it('schedules the next refresh from the accepted likes value', function (int $likes, int $hours) {
    $profile = Profile::factory()->withValidData(likes: 1, revision: 1)->create(['username' => 'madison420ivy']);
    Http::fake(['upstream.test/*' => Http::response(json_encode(['revision' => 2, 'profile' => ['likes' => $likes]]))]);
    $this->freezeSecond();

    runRefresh($profile);

    expect($profile->next_refresh_at->equalTo(now()->addHours($hours)))->toBeTrue();
})->with([[121000, 24], [100000, 72]]);

it('queues due profiles once and does not queue them again while pending', function () {
    Queue::fake();
    $due = Profile::factory()->count(3)->create(['next_refresh_at' => now()->subMinute()]);
    Profile::factory()->create(['next_refresh_at' => now()->addHour()]);

    $first = app(RefreshDispatcher::class)->dispatchDue();
    $second = app(RefreshDispatcher::class)->dispatchDue();

    expect($first)->toBe(3)->and($second)->toBe(0);
    Queue::assertPushedOn('refresh', RefreshProfile::class);
    Queue::assertCount(3);
    expect($due->fresh()->pluck('pending_refresh_id')->filter()->count())->toBe(3);
});

it('ignores a duplicate trigger for a profile that is already queued', function () {
    Queue::fake();
    $profile = Profile::factory()->create();

    $first = app(RefreshDispatcher::class)->dispatch($profile);
    $second = app(RefreshDispatcher::class)->dispatch($profile);

    expect($first)->not->toBeNull()->and($second)->toBeNull();
    Queue::assertCount(1);
});

it('re-queues a refresh that has been pending longer than the stuck threshold', function () {
    Queue::fake();
    $profile = Profile::factory()->create([
        'pending_refresh_id' => 'lost-refresh',
        'refresh_queued_at' => now()->subMinutes(61),
    ]);

    expect(app(RefreshDispatcher::class)->dispatch($profile))->not->toBeNull();
    Queue::assertCount(1);
});
