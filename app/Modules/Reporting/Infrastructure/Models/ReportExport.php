<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Models;

use App\Modules\Reporting\Domain\ExportableReport;
use App\Modules\Reporting\Domain\ExportStatus;
use App\Shared\Infrastructure\Persistence\Model;
use App\Shared\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;

/**
 * @property string $id
 * @property string $tenant_id
 * @property ExportableReport $report
 * @property array<string, string|int|null> $parameters
 * @property ExportStatus $status
 * @property string|null $requested_by
 * @property string|null $path
 * @property int|null $row_count
 * @property int|null $size_bytes
 * @property string|null $error
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $expires_at
 */
final class ReportExport extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'report',
        'parameters',
        'status',
        'requested_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'report' => ExportableReport::class,
            'parameters' => 'array',
            'status' => ExportStatus::class,
            'row_count' => 'integer',
            'size_bytes' => 'integer',
            'completed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }
}
