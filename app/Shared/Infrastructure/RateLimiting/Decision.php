<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimiting;

use InvalidArgumentException;

/**
 * The outcome of taking from one or more buckets at once, reported for the
 * bucket that binds: the one with the fewest tokens left.
 */
final readonly class Decision
{
    private function __construct(
        public bool $allowed,
        public string $scope,
        public int $limit,
        public int $remaining,
        // Seconds until the binding bucket is full again.
        public int $resetAfter,
        // Seconds until the request would be allowed; 0 when it was.
        public int $retryAfter,
    ) {}

    /**
     * @param  list<Bucket>  $buckets
     * @param  list<float>  $tokensLeft  tokens in each bucket after the attempt, same order
     */
    public static function from(array $buckets, array $tokensLeft, bool $allowed, int $cost): self
    {
        if ($buckets === [] || count($buckets) !== count($tokensLeft)) {
            throw new InvalidArgumentException('Every bucket needs its token count.');
        }

        $binding = 0;
        $retryAfter = 0;

        foreach ($buckets as $i => $bucket) {
            if ($tokensLeft[$i] < $tokensLeft[$binding]) {
                $binding = $i;
            }

            if (! $allowed) {
                $retryAfter = max($retryAfter, $bucket->secondsToReach($tokensLeft[$i], max($cost, 1)));
            }
        }

        $bucket = $buckets[$binding];
        $tokens = $tokensLeft[$binding];

        return new self(
            allowed: $allowed,
            scope: $bucket->scope,
            limit: $bucket->capacity,
            remaining: max(0, (int) floor($tokens + Bucket::EPSILON)),
            resetAfter: $bucket->secondsToReach($tokens, $bucket->capacity),
            retryAfter: $allowed ? 0 : max(1, $retryAfter),
        );
    }

    /**
     * The RateLimit header fields (draft-ietf-httpapi-ratelimit-headers).
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        $headers = [
            'RateLimit-Limit' => (string) $this->limit,
            'RateLimit-Remaining' => (string) $this->remaining,
            'RateLimit-Reset' => (string) $this->resetAfter,
        ];

        if (! $this->allowed) {
            $headers['Retry-After'] = (string) $this->retryAfter;
        }

        return $headers;
    }
}
