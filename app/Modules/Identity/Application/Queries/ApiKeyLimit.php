<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Queries;

final readonly class ApiKeyLimit
{
    public function __construct(
        public string $apiKeyId,
        // Null: no limit of its own was set.
        public ?int $requestsPerMinute,
    ) {}
}
