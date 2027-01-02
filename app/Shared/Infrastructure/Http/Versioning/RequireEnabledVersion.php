<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Versioning;

use App\Shared\Infrastructure\Features\Feature;
use App\Shared\Infrastructure\Features\TenantFeatures;
use App\Shared\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A version behind a feature flag exists only for the tenants that have the
 * flag: for the others its routes answer 404, as if it had not shipped.
 * Runs once the tenant is known (the "tenant" middleware group).
 */
final readonly class RequireEnabledVersion
{
    /** Versions that are rolled out per tenant, and the flag that decides. */
    private const FLAGGED = ['v2' => Feature::ApiV2];

    public function __construct(
        private TenantContext $tenant,
        private TenantFeatures $features,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $flag = self::FLAGGED[ApiVersion::of($request)] ?? null;

        if ($flag instanceof Feature && ! $this->features->active($this->tenant->id(), $flag)) {
            throw new NotFoundHttpException('This API version is not enabled for your tenant.');
        }

        return $next($request);
    }
}
