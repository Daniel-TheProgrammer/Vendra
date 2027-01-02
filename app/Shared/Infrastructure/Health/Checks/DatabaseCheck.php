<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health\Checks;

use App\Shared\Infrastructure\Health\HealthCheck;
use Illuminate\Database\ConnectionResolverInterface;

final readonly class DatabaseCheck implements HealthCheck
{
    public function __construct(private ConnectionResolverInterface $connections) {}

    public function name(): string
    {
        return 'database';
    }

    public function check(): void
    {
        $this->connections->connection()->select('SELECT 1');
    }
}
