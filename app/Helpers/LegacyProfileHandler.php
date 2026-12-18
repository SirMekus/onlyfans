<?php

namespace App\Helpers;

use App\Data\ParsedProfile;
use Illuminate\Http\Client\Response;

/**
 * INCIDENT REPRODUCTION ONLY: the parsing done by the handler that ran when the
 * incident started. Kept so the regression suite and the workload can show the
 * "before" behaviour. LegacyRefreshProfile writes the result without any checks.
 *
 * Bugs, on purpose:
 *  - reads likes from data.likes only, so the new {"data": {"profile": {"likes": ...}}} shape reads as missing;
 *  - defaults a missing likes value to 0 instead of rejecting the response;
 *  - never checks the HTTP status or validates anything, so error bodies parse as a profile.
 *
 * Fields it cannot find are null, including the revision.
 */
class LegacyProfileHandler
{
    public function parse(Response $response): ParsedProfile
    {
        $json = $response->json('data');
        $json = is_array($json) ? $json : [];

        return new ParsedProfile(
            likes: (int) ($json['likes'] ?? 0),
            revision: isset($json['revision']) ? (int) $json['revision'] : null,
            format: ProfilePayloadParser::FORMAT_TOP_LEVEL,
            upstreamId: isset($json['id']) ? (int) $json['id'] : null,
            username: isset($json['username']) ? (string) $json['username'] : null,
            name: isset($json['name']) ? (string) $json['name'] : null,
            about: isset($json['about']) ? (string) $json['about'] : null,
            avatarUrl: isset($json['avatar']) ? (string) $json['avatar'] : null,
            postsCount: isset($json['postsCount']) ? (int) $json['postsCount'] : null,
            photosCount: isset($json['photosCount']) ? (int) $json['photosCount'] : null,
            videosCount: isset($json['videosCount']) ? (int) $json['videosCount'] : null,
            subscribersCount: isset($json['subscribersCount']) ? (int) $json['subscribersCount'] : null,
            data: $json,
        );
    }
}
