<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Application\Queries\FindTenant;
use App\Modules\Tenancy\Application\Queries\TenantSnapshot;
use App\Shared\Infrastructure\Features\Feature;
use App\Shared\Infrastructure\Features\TenantFeatures;
use Illuminate\Console\Command;

final class TenantFeatureCommand extends Command
{
    protected $signature = 'tenant:feature
        {tenant : Tenant id or slug}
        {feature? : Flag to change; omit to list the tenant\'s flags}
        {state? : on, off, or default (forget the tenant\'s value)}';

    protected $description = 'Show or change a tenant\'s feature flags';

    public function handle(FindTenant $findTenant, TenantFeatures $features): int
    {
        $key = $this->argument('tenant');
        $tenant = is_string($key) ? $findTenant($key) : null;

        if (! $tenant instanceof TenantSnapshot) {
            $this->components->error(sprintf('Tenant "%s" not found.', is_string($key) ? $key : ''));

            return self::FAILURE;
        }

        $name = $this->argument('feature');

        if (is_string($name)) {
            $feature = Feature::tryFrom($name);
            $state = $this->argument('state');

            if (! $feature instanceof Feature) {
                $this->components->error(sprintf('No feature "%s". Known: %s.', $name, implode(', ', array_column(Feature::cases(), 'value'))));

                return self::FAILURE;
            }

            match ($state) {
                'on' => $features->set($tenant->id, $feature, true),
                'off' => $features->set($tenant->id, $feature, false),
                'default' => $features->reset($tenant->id, $feature),
                default => null,
            };

            if (! in_array($state, ['on', 'off', 'default'], true)) {
                $this->components->error('State must be on, off or default.');

                return self::FAILURE;
            }
        }

        $flags = $features->all($tenant->id);

        $this->table(['Feature', 'Active', 'What it is'], array_map(
            static fn (Feature $feature): array => [$feature->value, $flags[$feature->value] ? 'yes' : 'no', $feature->description()],
            Feature::cases(),
        ));

        return self::SUCCESS;
    }
}
