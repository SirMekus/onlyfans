<?php

namespace App\Data;

/**
 * Raw outcome of one upstream HTTP attempt: either a response or a transport error.
 */
final readonly class FetchResult
{
    /**
     * @param  array<string, string>  $headers  lower-cased header names
     */
    public function __construct(
        public ?int $status,
        public string $body,
        public array $headers,
        public int $durationMs,
        public ?string $transportError = null,
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
