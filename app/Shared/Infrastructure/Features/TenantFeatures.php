<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Features;

use Laravel\Pennant\FeatureManager;

/**
 * Which features a tenant has. The only door to Pennant: the scope is always
 * a tenant, never the signed-in user, so everyone in a tenant sees the same
 * product.
 *
 * A tenant's value is stored the first time it is asked for and stays until
 * someone changes it (tenant:feature): changing a default reaches the
 * tenants that have not been asked about yet, which is what a gradual
 * rollout wants.
 */
final readonly class TenantFeatures
{
    public function __construct(private FeatureManager $pennant) {}

    public function active(string $tenantId, Feature $feature): bool
    {
        return $this->pennant->for($this->scope($tenantId))->active($feature->value);
    }

    /**
     * @return array<string, bool> every flag, by name
     */
    public function all(string $tenantId): array
    {
        $flags = [];

        foreach (Feature::cases() as $feature) {
            $flags[$feature->value] = $this->active($tenantId, $feature);
        }

        return $flags;
    }

    public function set(string $tenantId, Feature $feature, bool $active): void
    {
        $scoped = $this->pennant->for($this->scope($tenantId));

        $active ? $scoped->activate($feature->value) : $scoped->deactivate($feature->value);
    }

    /**
     * Back to the default, decided again the next time it is asked for.
     */
    public function reset(string $tenantId, Feature $feature): void
    {
        $this->pennant->for($this->scope($tenantId))->forget($feature->value);
    }

    private function scope(string $tenantId): string
    {
        return 'tenant:'.$tenantId;
    }
}
