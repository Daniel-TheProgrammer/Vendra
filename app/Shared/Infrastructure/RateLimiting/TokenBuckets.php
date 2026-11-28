<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimiting;

interface TokenBuckets
{
    /**
     * Takes $cost tokens from every bucket, or from none: the request is
     * allowed only if each bucket holds at least $cost tokens. With a cost of
     * 0 nothing is taken and the answer says whether one token is available.
     *
     * @param  non-empty-list<Bucket>  $buckets
     *
     * @throws RateLimiterUnavailable when the store cannot be reached
     */
    public function take(array $buckets, int $cost = 1): Decision;
}
