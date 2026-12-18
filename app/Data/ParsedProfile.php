<?php

namespace App\Data;

use App\Helpers\ProfilePayloadParser;

/**
 * An upstream profile. ProfilePayloadParser only builds validated ones, with a
 * revision. LegacyProfileHandler (incident reproduction) leaves anything it cannot
 * find null, so revision is nullable; ProfileStore refuses a profile without one.
 */
final readonly class ParsedProfile
{
    /**
     * @param  array<string, mixed>  $data  the upstream profile object as received
     */
    public function __construct(
        public int $likes,
        public ?int $revision,
        public string $format,
        public ?int $upstreamId,
        public ?string $username,
        public ?string $name,
        public ?string $about,
        public ?string $avatarUrl,
        public ?int $postsCount,
        public ?int $photosCount,
        public ?int $videosCount,
        public ?int $subscribersCount,
        public array $data,
    ) {}

    /**
     * Columns written to the profiles table when this response is accepted.
     *
     * @return array<string, mixed>
     */
    public function toProfileAttributes(): array
    {
        return [
            'likes' => $this->likes,
            'revision' => $this->revision,
            'upstream_id' => $this->upstreamId,
            'name' => $this->name,
            'about' => $this->about,
            'avatar_url' => $this->avatarUrl,
            'posts_count' => $this->postsCount,
            'photos_count' => $this->photosCount,
            'videos_count' => $this->videosCount,
            'subscribers_count' => $this->subscribersCount,
            'data' => json_encode($this->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }
}
