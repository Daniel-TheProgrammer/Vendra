<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure\Meilisearch;

use App\Shared\Infrastructure\Health\HealthCheck;
use App\Shared\Infrastructure\Health\Unhealthy;
use Meilisearch\Client;

/**
 * Meilisearch answers GET /health with "available". Registered only when it
 * is the configured engine.
 */
final readonly class MeilisearchCheck implements HealthCheck
{
    public function __construct(private Client $client) {}

    public function name(): string
    {
        return 'meilisearch';
    }

    public function check(): void
    {
        $status = $this->client->health()['status'] ?? null;

        if ($status !== 'available') {
            throw new Unhealthy(sprintf('Reports "%s".', is_string($status) ? $status : 'unknown'));
        }
    }
}
