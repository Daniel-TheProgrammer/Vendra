<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domain;

enum TenantPlan: string
{
    case Free = 'free';
    case Pro = 'pro';
    case Enterprise = 'enterprise';

    /**
     * Sustained API requests per minute, for the whole tenant (docs/rate-limits.md).
     */
    public function requestsPerMinute(): int
    {
        return match ($this) {
            self::Free => 60,
            self::Pro => 600,
            self::Enterprise => 3000,
        };
    }

    /**
     * Requests a tenant may make at once after a quiet spell: a full minute's
     * allowance. Higher bursts would let a client front-load far more than its
     * plan in the first seconds of every minute.
     */
    public function burst(): int
    {
        return $this->requestsPerMinute();
    }
}
