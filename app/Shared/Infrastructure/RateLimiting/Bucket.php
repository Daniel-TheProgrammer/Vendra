<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimiting;

use InvalidArgumentException;

/**
 * A token bucket: holds at most $capacity tokens and refills continuously at
 * $perMinute. A request takes one token; an empty bucket refuses.
 *
 * The capacity is the burst a client may spend at once, the refill rate its
 * sustained rate. $scope names the bucket to clients ("tenant", "api_key",
 * "ip") and never contains an identifier.
 */
final readonly class Bucket
{
    /**
     * Tolerance for the fractions refills accumulate: 1 - 1e-9 tokens is a token.
     */
    public const EPSILON = 1e-9;

    public function __construct(
        public string $key,
        public string $scope,
        public int $capacity,
        public int $perMinute,
    ) {
        if ($capacity < 1 || $perMinute < 1) {
            throw new InvalidArgumentException('A bucket needs a capacity and a rate of at least 1.');
        }
    }

    public static function perMinute(string $key, string $scope, int $perMinute, ?int $burst = null): self
    {
        return new self($key, $scope, $burst ?? $perMinute, $perMinute);
    }

    /**
     * Whole seconds until the bucket refills from $tokens to $target.
     */
    public function secondsToReach(float $tokens, float $target): int
    {
        $missing = $target - $tokens - self::EPSILON;

        return $missing <= 0 ? 0 : (int) ceil($missing * 60 / $this->perMinute);
    }
}
