<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health\Checks;

use App\Shared\Infrastructure\Health\HealthCheck;
use Illuminate\Contracts\Redis\Factory as Redis;

/**
 * Redis holds the queues, the cache, the rate limiters and the locks.
 */
final readonly class RedisCheck implements HealthCheck
{
    public function __construct(private Redis $redis) {}

    public function name(): string
    {
        return 'redis';
    }

    public function check(): void
    {
        $this->redis->connection()->command('ping');
    }
}
