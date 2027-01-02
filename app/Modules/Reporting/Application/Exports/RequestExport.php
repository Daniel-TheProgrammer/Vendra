<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\Exports;

use App\Modules\Reporting\Domain\ExportableReport;
use App\Modules\Reporting\Domain\ExportStatus;
use App\Modules\Reporting\Infrastructure\Models\ReportExport;
use App\Shared\Application\Transaction\TransactionRunner;

/**
 * Records an export request. The file is built by a queued job (the caller
 * dispatches it after commit) and the requester polls or is e-mailed.
 */
final readonly class RequestExport
{
    public function __construct(
        private TransactionRunner $transaction,
    ) {}

    /**
     * @param  array<string, string|int|null>  $parameters  validated
     */
    public function __invoke(ExportableReport $report, array $parameters, ?string $requestedBy): ReportExport
    {
        return $this->transaction->run(static fn (): ReportExport => ReportExport::query()->create([
            'report' => $report,
            'parameters' => array_filter($parameters, static fn (string|int|null $value): bool => $value !== null),
            'status' => ExportStatus::Pending,
            'requested_by' => $requestedBy,
        ]));
    }
}
