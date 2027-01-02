<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\Exports;

use App\Modules\Identity\Application\Queries\MemberEmail;
use App\Modules\Reporting\Domain\ExportStatus;
use App\Modules\Reporting\Infrastructure\Models\ReportExport;
use App\Modules\Reporting\Infrastructure\Notifications\ExportReady;
use App\Shared\Application\Clock\Clock;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

/**
 * Builds a requested export: writes its rows as CSV to object storage, marks
 * it ready, and e-mails the person who asked a link to it.
 */
final readonly class BuildExport
{
    public function __construct(
        private ExportRows $rows,
        private ExportFiles $files,
        private TenantContext $tenant,
        private Clock $clock,
        private Config $config,
        private MemberEmail $memberEmail,
    ) {}

    public function __invoke(string $tenantId, string $exportId): void
    {
        $this->tenant->runAs($tenantId, function () use ($tenantId, $exportId): void {
            $export = ReportExport::query()->whereKey($exportId)->first();

            // Built already (a retried job), or gone: nothing to do.
            if (! $export instanceof ReportExport || $export->status !== ExportStatus::Pending) {
                return;
            }

            $path = sprintf('report-exports/%s/%s.csv', $tenantId, $export->id);
            [$rows, $bytes] = $this->write($export, $path);
            $now = $this->clock->now()->utc();

            $export->forceFill([
                'status' => ExportStatus::Ready,
                'path' => $path,
                'row_count' => $rows,
                'size_bytes' => $bytes,
                'completed_at' => $now,
                'expires_at' => $now->addDays($this->config->integer('reports.exports.retention_days', 7)),
            ])->save();

            $this->notify($export, $tenantId);
        });
    }

    /**
     * After the last attempt: the export is failed for good, with a reason
     * the requester may see.
     */
    public function fail(string $tenantId, string $exportId, ?Throwable $reason): void
    {
        $this->tenant->runAs($tenantId, static function () use ($exportId, $reason): void {
            ReportExport::query()->whereKey($exportId)->where('status', ExportStatus::Pending)->update([
                'status' => ExportStatus::Failed,
                'error' => mb_substr('The export could not be built'.($reason instanceof Throwable ? ': '.class_basename($reason) : '').'. Request it again.', 0, 500),
            ]);
        });
    }

    /**
     * @return array{int, int} data rows and bytes written
     */
    private function write(ReportExport $export, string $path): array
    {
        $stream = fopen('php://temp/maxmemory:8388608', 'w+b');

        if ($stream === false) {
            throw new RuntimeException('Cannot open a temporary stream for the export.');
        }

        try {
            $lines = 0;

            foreach ($this->rows->of($export->report, $export->parameters) as $cells) {
                fputcsv($stream, array_map($this->cell(...), $cells), escape: '');
                $lines++;
            }

            $bytes = (int) ftell($stream);
            rewind($stream);
            $this->files->put($path, $stream);

            return [max(0, $lines - 1), $bytes];
        } finally {
            fclose($stream);
        }
    }

    /**
     * Text that a spreadsheet would read as a formula ("=HYPERLINK(…)" as a
     * product name) is prefixed with an apostrophe so it stays text. Numbers,
     * negative ones included, are left alone.
     */
    private function cell(string|int $value): string
    {
        $text = (string) $value;

        return $text !== '' && ! is_numeric($text) && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }

    private function notify(ReportExport $export, string $tenantId): void
    {
        if ($export->requested_by === null || $export->path === null || $export->expires_at === null) {
            return;
        }

        $email = ($this->memberEmail)($export->requested_by, $tenantId);

        if ($email === null) {
            return;
        }

        $linkExpires = $this->clock->now()->addHours($this->config->integer('reports.exports.email_link_hours', 24))->min($export->expires_at);
        $url = $this->files->temporaryUrl($export->path, $linkExpires, $export->report->value.'-'.$export->id.'.csv');

        Notification::route('mail', $email)->notify(new ExportReady($export->id, $export->report->value, $url, $linkExpires));
    }
}
