<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use RuntimeException;

/**
 * A queued job that cannot succeed.
 */
final class AlwaysFails implements ShouldQueue
{
    use Dispatchable;

    public const REASON = 'The downstream service is gone.';

    public function handle(): never
    {
        throw new RuntimeException(self::REASON);
    }
}
