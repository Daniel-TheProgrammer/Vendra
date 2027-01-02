<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimiting;

use App\Shared\Application\Clock\Clock;
use Illuminate\Contracts\Redis\Factory as Redis;
use Illuminate\Redis\Connections\PhpRedisConnection;
use LogicException;
use Throwable;

/**
 * Token buckets in Redis, checked and taken from in one Lua script so that
 * concurrent requests on any number of app servers never overspend a bucket,
 * and a request refused by one bucket costs nothing in the others.
 *
 * A bucket is a hash {t: tokens, at: last refill, in microseconds} that
 * expires once it would be full again anyway. Time comes from the application
 * clock (servers are NTP-synced; a clock that steps back refills nothing).
 * Elapsed time is an exact integer and the rate a ratio (per minute), so a
 * second at 60/min refills exactly one token; the fractions that remain are
 * absorbed by Bucket::EPSILON.
 */
final readonly class RedisTokenBuckets implements TokenBuckets
{
    private const SCRIPT = <<<'LUA'
        local now = tonumber(ARGV[1])
        local cost = tonumber(ARGV[2])
        local need = math.max(cost, 1) - tonumber(ARGV[3])
        local state = {}
        local allowed = 1

        for i = 1, #KEYS do
            local capacity = tonumber(ARGV[2 + i * 2])
            local per_minute = tonumber(ARGV[3 + i * 2])
            local stored = redis.call('HMGET', KEYS[i], 't', 'at')
            local tokens = tonumber(stored[1])
            local at = tonumber(stored[2])

            if tokens == nil or at == nil then
                tokens = capacity
                at = now
            elseif now > at then
                tokens = math.min(capacity, tokens + (now - at) * per_minute / 60000000)
                at = now
            end

            state[i] = {tokens, at, math.ceil(capacity * 60000 / per_minute) + 1000}

            if tokens < need then
                allowed = 0
            end
        end

        local result = {allowed}

        for i = 1, #KEYS do
            local tokens = state[i][1]

            if allowed == 1 then
                tokens = math.max(0, tokens - cost)
            end

            redis.call('HSET', KEYS[i], 't', tostring(tokens), 'at', string.format('%d', state[i][2]))
            redis.call('PEXPIRE', KEYS[i], state[i][3])
            result[i + 1] = tostring(tokens)
        end

        return result
        LUA;

    public function __construct(
        private Redis $redis,
        private Clock $clock,
        private string $connection,
        private string $prefix,
    ) {}

    public function take(array $buckets, int $cost = 1): Decision
    {
        $keys = [];
        $arguments = [$this->clock->now()->format('Uu'), (string) max(0, $cost), sprintf('%.12F', Bucket::EPSILON)];

        foreach ($buckets as $bucket) {
            $keys[] = $this->prefix.$bucket->key;
            $arguments[] = (string) $bucket->capacity;
            $arguments[] = (string) $bucket->perMinute;
        }

        try {
            // phpredis connects here, so this can fail like the call itself.
            $reply = $this->connection()->eval(self::SCRIPT, count($keys), ...$keys, ...$arguments);
        } catch (LogicException $misconfigured) {
            throw $misconfigured;
        } catch (Throwable $exception) {
            throw new RateLimiterUnavailable('The rate limit store could not be reached.', $exception->getCode(), previous: $exception);
        }

        if (! is_array($reply) || count($reply) !== count($buckets) + 1) {
            throw new RateLimiterUnavailable('The rate limit store answered unexpectedly.');
        }

        $tokens = array_map(floatval(...), array_slice(array_values($reply), 1));

        return Decision::from($buckets, $tokens, (int) $reply[0] === 1, $cost);
    }

    private function connection(): PhpRedisConnection
    {
        $connection = $this->redis->connection($this->connection);

        if (! $connection instanceof PhpRedisConnection) {
            throw new LogicException('Rate limiting needs the phpredis client (REDIS_CLIENT=phpredis).');
        }

        return $connection;
    }
}
