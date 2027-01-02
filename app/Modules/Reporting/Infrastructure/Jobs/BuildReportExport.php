<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Jobs;

use App\Modules\Reporting\Application\Exports\BuildExport;
use App\Shared\Infrastructure\Queue\QueueName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class BuildReportExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 600;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public function __construct(
        public readonly string $tenantId,
        public readonly string $exportId,
    ) {
        $this->onQueue(QueueName::REPORTS);
    }

    public function handle(BuildExport $build): void
    {
        $build($this->tenantId, $this->exportId);
    }

    public function failed(?Throwable $exception): void
    {
        app(BuildExport::class)->fail($this->tenantId, $this->exportId, $exception);
    }
}
