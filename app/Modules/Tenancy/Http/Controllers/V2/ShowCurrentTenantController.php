<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers\V2;

use App\Modules\Tenancy\Http\Resources\V2\TenantV2Resource;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Tenancy\TenantContext;

final class ShowCurrentTenantController
{
    public function __invoke(TenantContext $context): TenantV2Resource
    {
        return new TenantV2Resource(Tenant::query()->findOrFail($context->id()));
    }
}
