<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Features;

/**
 * The feature flags. Each is decided per tenant (TenantFeatures); a flag
 * that every tenant has had for a release is deleted, code and all.
 */
enum Feature: string
{
    /** The v2 API (ADR 0013). Off: the tenant's v2 requests answer 404. */
    case ApiV2 = 'api_v2';

    /** Cached report responses. Off: every report is computed when asked for. */
    case ReportingCache = 'reporting_cache';

    public function description(): string
    {
        return match ($this) {
            self::ApiV2 => 'Version 2 of the API',
            self::ReportingCache => 'Cached report responses',
        };
    }
}
