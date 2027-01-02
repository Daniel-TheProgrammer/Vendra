<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Reporting\Application\Exports\ExportFiles;
use App\Modules\Reporting\Application\Exports\RequestExport;
use App\Modules\Reporting\Application\Queries\TopProducts;
use App\Modules\Reporting\Domain\ExportableReport;
use App\Modules\Reporting\Domain\ExportStatus;
use App\Modules\Reporting\Domain\Granularity;
use App\Modules\Reporting\Domain\InvalidReportPeriod;
use App\Modules\Reporting\Domain\ReportPeriod;
use App\Modules\Reporting\Infrastructure\Jobs\BuildReportExport;
use App\Modules\Reporting\Infrastructure\Models\ReportExport;
use App\Shared\Application\Clock\Clock;
use App\Shared\Domain\Money\Currency;
use App\Shared\Infrastructure\Http\Versioning\VersionedRoute;
use App\Shared\Infrastructure\OpenApi\ProblemResponse;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ExportController
{
    /**
     * POST /reports/exports {"report": "sales", "from": "…", "to": "…", …}
     * 202: the file is built in the background. A person who asked is
     * e-mailed a link; anyone polls GET /reports/exports/{id}.
     */
    #[ProblemResponse(InvalidReportPeriod::class)]
    public function store(Request $request, RequestExport $requestExport, ExportFiles $files, Clock $clock, Config $config): JsonResponse
    {
        $validated = $request->validate([
            'report' => ['required', Rule::enum(ExportableReport::class)],
            ...ReportController::periodRules(),
            'group_by' => ['sometimes', Rule::enum(Granularity::class)],
            'currency' => [Rule::requiredIf($request->input('report') === ExportableReport::TopProducts->value), Rule::enum(Currency::class)],
            'by' => ['sometimes', Rule::in(['revenue', 'units'])],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.TopProducts::MAX_LIMIT],
        ]);

        $report = ExportableReport::from((string) $validated['report']);
        ReportPeriod::between((string) $validated['from'], (string) $validated['to']);

        $parameters = array_intersect_key($validated, array_flip(['from', 'to', 'group_by', 'currency', 'by', 'limit']));
        /** @var array<string, string|int> $parameters */
        $requester = $request->user()?->getAuthIdentifier();
        $export = $requestExport($report, $parameters, is_string($requester) ? $requester : null);

        BuildReportExport::dispatch($export->tenant_id, $export->id)->afterCommit();

        return (new JsonResponse(['data' => $this->present($export, $files, $clock, $config)], 202))
            ->header('Location', VersionedRoute::url('reports.exports.show', ['export' => $export->id]));
    }

    /**
     * GET /reports/exports/{id}: the status, and once ready a download URL
     * valid for a few minutes (ask again for a fresh one).
     */
    public function show(string $export, ExportFiles $files, Clock $clock, Config $config): JsonResponse
    {
        $record = ReportExport::query()->whereKey($export)->firstOrFail();

        return new JsonResponse(['data' => $this->present($record, $files, $clock, $config)], 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ReportExport $export, ExportFiles $files, Clock $clock, Config $config): array
    {
        $download = $this->download($export, $files, $clock, $config);

        return [
            'id' => $export->id,
            'report' => $export->report->value,
            'parameters' => $export->parameters,
            'status' => $export->status->value,
            'row_count' => $export->row_count,
            'size_bytes' => $export->size_bytes,
            'error' => $export->error,
            'download' => $download,
            'created_at' => $export->created_at->utc()->toIso8601ZuluString(),
            'completed_at' => $export->completed_at?->utc()->toIso8601ZuluString(),
            'file_expires_at' => $export->status === ExportStatus::Ready ? $export->expires_at?->utc()->toIso8601ZuluString() : null,
        ];
    }

    /**
     * A short-lived link to the file, only once it is ready.
     *
     * @return array{url: string, expires_at: string}|null
     */
    private function download(ReportExport $export, ExportFiles $files, Clock $clock, Config $config): ?array
    {
        if ($export->status !== ExportStatus::Ready || $export->path === null || $export->expires_at === null) {
            return null;
        }

        $until = $clock->now()->addMinutes($config->integer('reports.exports.api_link_minutes', 15))->min($export->expires_at);

        return [
            'url' => $files->temporaryUrl($export->path, $until, $export->report->value.'-'.$export->id.'.csv'),
            'expires_at' => $until->utc()->toIso8601ZuluString(),
        ];
    }
}
