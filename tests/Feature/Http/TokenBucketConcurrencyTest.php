<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Shared\Infrastructure\RateLimiting\Bucket;
use App\Shared\Infrastructure\RateLimiting\TokenBuckets;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RacesWorkers;
use Tests\TestCase;

final class TokenBucketConcurrencyTest extends TestCase
{
    use RacesWorkers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareRace();
        $this->freezeClock();
    }

    protected function tearDown(): void
    {
        $this->endRace();
        parent::tearDown();
    }

    #[Test]
    public function concurrent_requests_never_overspend_a_bucket(): void
    {
        $tenant = Bucket::perMinute('tenant:race', 'tenant', 60, 10);
        $key = Bucket::perMinute('api-key:race', 'api_key', 60, 25);

        $results = $this->race(30, function () use ($tenant, $key): string {
            $decision = $this->app->make(TokenBuckets::class)->take([$tenant, $key]);

            return $decision->allowed ? 'allowed' : 'refused';
        });

        $counts = array_count_values($results);
        self::assertSame(['allowed' => 10, 'refused' => 20], [
            'allowed' => $counts['allowed'] ?? 0,
            'refused' => $counts['refused'] ?? 0,
        ], implode("\n", array_unique($results)));

        // The key bucket paid only for the ten requests the tenant allowed.
        $after = $this->app->make(TokenBuckets::class)->take([$key], 0);
        self::assertSame(15, $after->remaining);
    }
}
