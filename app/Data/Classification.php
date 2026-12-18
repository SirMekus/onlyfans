<?php

namespace App\Data;

use App\Enum\AttemptOutcome;

final readonly class Classification
{
    public function __construct(
        public AttemptOutcome $outcome,
        public ?int $httpStatus,
        public string $message,
        public ?ParsedProfile $profile = null,
        public ?int $retryAfterSeconds = null,
    ) {}
}
