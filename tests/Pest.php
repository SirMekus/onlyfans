<?php

use App\Jobs\LegacyRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => Sleep::fake())
    ->in('Feature');

/**
 * Raw body of a recorded upstream response in tests/Fixtures/upstream.
 */
function upstreamFixture(string $name): string
{
    return trim(file_get_contents(__DIR__."/Fixtures/upstream/{$name}.json"));
}

/**
 * Run one delivery of the configured refresh job (REFRESH_HANDLER, default v2)
 * in-process, with queue interactions faked so release()/fail() can be asserted.
 */
function runRefresh(Profile $profile, ?string $refreshId = null, ?string $handler = null): RefreshProfile|LegacyRefreshProfile
{
    $refreshId ??= (string) Str::uuid();
    $handler ??= config('refresh.handler');

    Profile::query()->whereKey($profile->id)->update(['pending_refresh_id' => $refreshId, 'refresh_queued_at' => now()]);

    $job = $handler === 'legacy'
        ? new LegacyRefreshProfile($profile->id, $refreshId)
        : new RefreshProfile($profile->id, $refreshId);

    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $profile->refresh();

    return $job;
}
