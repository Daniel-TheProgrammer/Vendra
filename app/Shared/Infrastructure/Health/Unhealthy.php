<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use RuntimeException;

/**
 * A component answered, and the answer is bad. The message is operational,
 * safe to show on an unauthenticated endpoint: no hosts, no credentials.
 */
final class Unhealthy extends RuntimeException {}
