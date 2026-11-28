<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Console;

use App\Modules\Reporting\Application\Exports\ExportFiles;
use App\Modules\Reporting\Domain\ExportStatus;
use App\Modules\Reporting\Infrastructure\Models\ReportExport;
use App\Modules\Tenancy\Application\Queries\AllTenantIds;
use App\Shared\Application\Clock\Clock;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Deletes export files past their retention. The record stays, marked
 * expired, so GET /reports/exports/{id} explains instead of answering 404.
 */
final class PruneReportExportsCommand extends Command
{
    protected $signature = 'reports:prune-exports';

    protected $description = 'Delete report export files past their retention';

    public function handle(ExportFiles $files, TenantContext $context, AllTenantIds $allTenants, Clock $clock): int
    {
        $now = $clock->now()->utc();
        $pruned = 0;

        foreach ($allTenants() as $tenantId) {
            $pruned += $context->runAs($tenantId, static function () use ($files, $now): int {
                $count = 0;

                ReportExport::query()
                    ->where('status', ExportStatus::Ready)
                    ->where('expires_at', '<=', $now)
                    ->orderBy('id')
                    ->each(static function (ReportExport $export) use ($files, &$count): void {
                        if ($export->path !== null) {
                            $files->delete($export->path);
                        }

                        $export->forceFill(['status' => ExportStatus::Expired])->save();
                        $count++;
                    });

                return $count;
            });
        }

        $this->components->info(sprintf('Pruned %d export(s).', $pruned));

        return self::SUCCESS;
    }
}
