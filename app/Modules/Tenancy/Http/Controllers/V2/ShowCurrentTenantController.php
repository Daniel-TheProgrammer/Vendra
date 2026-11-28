<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers\V2;

use App\Modules\Tenancy\Http\Resources\V2\TenantResource;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Tenancy\TenantContext;

final class ShowCurrentTenantController
{
    public function __invoke(TenantContext $context): TenantResource
    {
        return new TenantResource(Tenant::query()->findOrFail($context->id()));
    }
}
