<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Resources\V2;

use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Infrastructure\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * The tenant in v2: its plan is an object carrying the limits a client must
 * stay within, so it no longer has to hard-code them per plan code.
 *
 * @mixin Tenant
 */
final class TenantV2Resource extends ApiResource
{
    public function __construct(Tenant $tenant)
    {
        parent::__construct($tenant);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Tenant $tenant */
        $tenant = $this->resource;

        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'plan' => [
                'code' => $tenant->plan->value,
                'rate_limit' => [
                    'requests_per_minute' => $tenant->plan->requestsPerMinute(),
                    'burst' => $tenant->plan->burst(),
                ],
            ],
            'status' => $tenant->status->value,
            'created_at' => $tenant->created_at?->toIso8601String(),
            'updated_at' => $tenant->updated_at?->toIso8601String(),
        ];
    }
}
