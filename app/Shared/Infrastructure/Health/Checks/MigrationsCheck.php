<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health\Checks;

use App\Shared\Infrastructure\Health\HealthCheck;
use App\Shared\Infrastructure\Health\Unhealthy;
use Illuminate\Database\Migrations\Migrator;

/**
 * The schema is the one this code was written for. During a deploy the new
 * release is not ready until its migrations have run.
 */
final readonly class MigrationsCheck implements HealthCheck
{
    public function __construct(private Migrator $migrator) {}

    public function name(): string
    {
        return 'migrations';
    }

    public function check(): void
    {
        $files = $this->migrator->getMigrationFiles($this->migrator->paths());
        $pending = array_diff(array_keys($files), $this->migrator->getRepository()->getRan());

        if ($pending !== []) {
            throw new Unhealthy(sprintf('%d pending.', count($pending)));
        }
    }
}
