<?php

namespace App\Support;

/**
 * "Full jitter" exponential backoff: a random delay in [floor, min(cap, base * 2^(n-1))].
 * Randomizing the whole window spreads retries out so released jobs do not wake together.
 */
class Backoff
{
    public static function fullJitter(int $attempt, float $baseSeconds, float $capSeconds, float $floorSeconds = 1.0): int
    {
        $window = min($capSeconds, $baseSeconds * (2 ** max(0, $attempt - 1)));
        $window = max($window, $floorSeconds);

        return (int) ceil($floorSeconds + (mt_rand() / mt_getrandmax()) * ($window - $floorSeconds));
    }
}
