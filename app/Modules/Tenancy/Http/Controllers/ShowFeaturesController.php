<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Shared\Infrastructure\Features\TenantFeatures;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

final class ShowFeaturesController
{
    /**
     * The feature flags of the current tenant: every flag, on or off, so a
     * client can decide what to offer without probing for 404s.
     *
     * @response array{data: array{api_v2: bool, reporting_cache: bool}}
     */
    public function __invoke(TenantContext $context, TenantFeatures $features): JsonResponse
    {
        return new JsonResponse(['data' => $features->all($context->id())]);
    }
}
