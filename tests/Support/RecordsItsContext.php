<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

/**
 * A queued job that notes the log context it ran with.
 */
final class RecordsItsContext implements ShouldQueue
{
    use Dispatchable;

    /** @var array<string, mixed>|null */
    public static ?array $seen = null;

    public function handle(): void
    {
        self::$seen = Context::all();
        Log::info('Job ran.');
    }
}
