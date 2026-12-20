<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;

/**
 * Local stand-in for OnlyFansAPI's GET /api/profiles/{username}, used by the
 * workload. Responses use the real envelope ({"data": ..., "_meta": ...}); the
 * account is the Bearer API key. State lives in Redis so
 * it is shared by the web server and every Horizon worker.
 *
 * Per account:  storm_until (unix ts) during which every request gets 429 without
 *               Retry-After or, error_ratio of the time, a 500 with an empty body;
 *               rate_per_sec, a fixed-window limit that also answers 429.
 * Per profile:  format (top_level|nested_profile), likes, revision.
 */
class FakeUpstream
{
    private const PREFIX = 'fake-upstream:';

    /**
     * @param  array{storm_seconds?: float, rate_per_sec?: int, error_ratio?: float, latency_ms?: int}  $options
     */
    public function configureAccount(string $account, array $options): void
    {
        $stormSeconds = $options['storm_seconds'] ?? 0;

        Redis::hmset(self::PREFIX."account:{$account}", [
            // 0 rather than "now" when there is no storm, so a clock that steps back cannot start one.
            'storm_until' => $stormSeconds > 0 ? microtime(true) + $stormSeconds : 0,
            'rate_per_sec' => $options['rate_per_sec'] ?? 0,
            'error_ratio' => $options['error_ratio'] ?? 0.2,
            'latency_ms' => $options['latency_ms'] ?? 40,
        ]);
    }

    public function setProfile(string $username, string $format, int $likes, int $revision, ?string $name = null): void
    {
        Redis::hmset(self::PREFIX."profile:{$username}", [
            'format' => $format,
            'likes' => $likes,
            'revision' => $revision,
            'name' => $name ?? ucfirst($username),
        ]);
    }

    public function reset(): void
    {
        $prefix = config('database.redis.options.prefix');
        foreach (Redis::keys(self::PREFIX.'*') as $key) {
            Redis::del(substr($key, strlen((string) $prefix)));
        }
    }

    /**
     * @return array<string, int> "<account>:<status>" => count
     */
    public function counters(): array
    {
        return array_map('intval', Redis::hgetall(self::PREFIX.'counters'));
    }

    /**
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    public function respond(?string $account, string $username): array
    {
        $account ??= 'unknown';
        $settings = Redis::hgetall(self::PREFIX."account:{$account}");
        usleep((int) ($settings['latency_ms'] ?? 40) * random_int(500, 1500));

        [$status, $headers, $body] = $this->decide($account, $username, $settings);
        Redis::hincrby(self::PREFIX.'counters', "{$account}:{$status}", 1);

        return [$status, $headers, $body];
    }

    /**
     * @param  array<string, string>  $settings
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function decide(string $account, string $username, array $settings): array
    {
        $json = ['Content-Type' => 'application/json'];
        $tooManyRequests = json_encode(['error' => 'Too Many Requests'], JSON_THROW_ON_ERROR);

        if ((float) ($settings['storm_until'] ?? 0) > microtime(true)) {
            return mt_rand() / mt_getrandmax() < (float) ($settings['error_ratio'] ?? 0.2)
                ? [500, [], '']
                : [429, $json, $tooManyRequests];
        }

        // Per-second window, and no rate-limit headers: the incident is 429s with no hint.
        $ratePerSec = (int) ($settings['rate_per_sec'] ?? 0);
        if ($ratePerSec > 0) {
            $window = self::PREFIX."rl:{$account}:".time();
            $count = Redis::incr($window);
            Redis::expire($window, 2);
            if ($count > $ratePerSec) {
                return [429, $json, $tooManyRequests];
            }
        }

        $profile = Redis::hgetall(self::PREFIX."profile:{$username}");
        if ($profile === []) {
            return [404, $json, json_encode(['error' => 'ONLYFANS_COM_ERROR', 'message' => 'User not found'], JSON_THROW_ON_ERROR)];
        }

        $object = [
            'id' => crc32($username),
            'username' => $username,
            'name' => $profile['name'],
            'about' => 'Fixture profile served by the local fake upstream.',
            'avatar' => "https://example.test/avatars/{$username}.jpg",
            'postsCount' => 1200,
            'photosCount' => 3400,
            'videosCount' => 560,
            'likes' => (int) $profile['likes'],
        ];

        $data = $profile['format'] === 'nested_profile'
            ? ['revision' => (int) $profile['revision'], 'profile' => $object]
            : ['revision' => (int) $profile['revision']] + $object;

        $payload = [
            'data' => $data,
            '_meta' => [
                '_credits' => ['used' => 1],
                '_cache' => ['is_cached' => false],
            ],
        ];

        return [200, $json, json_encode($payload, JSON_THROW_ON_ERROR)];
    }
}
