<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\RateLimiting;

use RuntimeException;

final class RateLimiterUnavailable extends RuntimeException {}
