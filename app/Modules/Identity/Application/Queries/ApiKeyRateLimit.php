<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Queries;

use App\Modules\Identity\Infrastructure\Models\ApiKey;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The limit of the API key a request authenticated with, for the API's rate
 * limiter. Null for people and anonymous requests.
 */
final class ApiKeyRateLimit
{
    public function __invoke(?Authenticatable $principal): ?ApiKeyLimit
    {
        if (! $principal instanceof ApiKey) {
            return null;
        }

        return new ApiKeyLimit($principal->id, $principal->requests_per_minute);
    }
}
