<?php

namespace App\Helpers;

use App\Data\ParsedProfile;
use App\Exceptions\InvalidProfileResponse;
use App\Models\Profile;
use Carbon\CarbonImmutable;
use JsonException;
use Throwable;

/**
 * Validates an upstream profile body before anything is written.
 *
 * OnlyFansAPI wraps the profile in an envelope: {"data": {...}, "_meta": {...}}.
 * Inside it, both formats seen during the incident are accepted:
 *   legacy:  {"data": {"revision": 10, "likes": 120000, ...}}
 *   current: {"data": {"revision": 11, "profile": {"likes": 121000, ...}}}
 * The real profile object calls the counter "favoritedCount"; it is accepted as an alias.
 * Bodies without the envelope are read the same way.
 *
 * The real API has no revision field. When the body carries none, the snapshot
 * time stands in for it, so an older snapshot never overwrites a newer one:
 * _meta._cache.cached_at for a cached response, otherwise the response time.
 */
class ProfilePayloadParser
{
    public const FORMAT_TOP_LEVEL = 'top_level';

    public const FORMAT_NESTED = 'nested_profile';

    /** @var list<string> */
    private const LIKES_KEYS = ['likes', 'favoritedCount'];

    /**
     * @throws InvalidProfileResponse
     */
    public function parse(string $body, string $expectedUsername, ?int $observedAt = null): ParsedProfile
    {
        if (trim($body) === '') {
            throw new InvalidProfileResponse('empty body');
        }

        if (strlen($body) > (int) config('refresh.max_response_bytes')) {
            throw new InvalidProfileResponse('body exceeds max_response_bytes');
        }

        try {
            $json = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidProfileResponse('malformed JSON');
        }

        if (! is_array($json) || array_is_list($json)) {
            throw new InvalidProfileResponse('body is not a JSON object');
        }

        $meta = null;
        if (array_key_exists('data', $json) && ! $this->hasLikes($json) && ! array_key_exists('profile', $json)) {
            if (! is_array($json['data']) || array_is_list($json['data'])) {
                throw new InvalidProfileResponse('"data" is not an object');
            }
            $meta = is_array($json['_meta'] ?? null) ? $json['_meta'] : [];
            $json = $json['data'];
        }

        $format = self::FORMAT_TOP_LEVEL;
        $profile = $json;

        if (array_key_exists('profile', $json)) {
            if (! is_array($json['profile']) || array_is_list($json['profile'])) {
                throw new InvalidProfileResponse('"profile" is not an object');
            }
            $format = self::FORMAT_NESTED;
            $profile = $json['profile'];
        }

        $likes = $this->likes($profile) ?? ($format === self::FORMAT_NESTED ? $this->likes($json) : null);
        if ($likes === null) {
            throw new InvalidProfileResponse('likes is missing');
        }

        $revision = $json['revision'] ?? $profile['revision'] ?? $this->snapshotRevision($meta, $observedAt);
        if (! is_int($revision) || $revision < 1) {
            throw new InvalidProfileResponse('revision is missing or not a positive integer');
        }

        $username = $this->string($profile, 'username') ?? $this->string($json, 'username');
        if ($username !== null && Profile::normalizeUsername($username) !== Profile::normalizeUsername($expectedUsername)) {
            throw new InvalidProfileResponse('username in response does not match the requested profile');
        }

        return new ParsedProfile(
            likes: $likes,
            revision: $revision,
            format: $format,
            upstreamId: $this->int($profile, 'id'),
            username: $username,
            name: $this->string($profile, 'name'),
            about: $this->string($profile, 'about'),
            avatarUrl: $this->string($profile, 'avatar'),
            postsCount: $this->int($profile, 'postsCount'),
            photosCount: $this->int($profile, 'photosCount'),
            videosCount: $this->int($profile, 'videosCount'),
            subscribersCount: $this->int($profile, 'subscribersCount'),
            data: $profile,
        );
    }

    /**
     * Returns null when no likes key exists. A present but invalid value throws:
     * explicit 0 is valid; negative, fractional, string or null values are not.
     *
     * @param  array<string, mixed>  $object
     *
     * @throws InvalidProfileResponse
     */
    private function likes(array $object): ?int
    {
        foreach (self::LIKES_KEYS as $key) {
            if (! array_key_exists($key, $object)) {
                continue;
            }

            $value = $object[$key];
            if (! is_int($value)) {
                throw new InvalidProfileResponse(sprintf('%s is not an integer (%s)', $key, get_debug_type($value)));
            }
            if ($value < 0) {
                throw new InvalidProfileResponse(sprintf('%s is negative', $key));
            }

            return $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function hasLikes(array $object): bool
    {
        return array_any(self::LIKES_KEYS, fn (string $key): bool => array_key_exists($key, $object));
    }

    /**
     * Unix time of the snapshot, for enveloped responses without a revision.
     *
     * @param  array<string, mixed>|null  $meta
     *
     * @throws InvalidProfileResponse
     */
    private function snapshotRevision(?array $meta, ?int $observedAt): ?int
    {
        if ($meta === null) {
            return null;
        }

        $cachedAt = $meta['_cache']['cached_at'] ?? null;
        if ($cachedAt === null) {
            return $observedAt;
        }

        try {
            if (! is_string($cachedAt)) {
                throw new InvalidProfileResponse('cached_at is not a string');
            }

            return CarbonImmutable::parse($cachedAt)->getTimestamp();
        } catch (Throwable) {
            throw new InvalidProfileResponse('_meta._cache.cached_at is not a valid timestamp');
        }
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function string(array $object, string $key): ?string
    {
        return isset($object[$key]) && is_string($object[$key]) ? $object[$key] : null;
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function int(array $object, string $key): ?int
    {
        return isset($object[$key]) && is_int($object[$key]) && $object[$key] >= 0 ? $object[$key] : null;
    }
}
