<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Reporting\Application\Queries\LedgerSummary;
use App\Modules\Reporting\Application\Queries\SalesReport;
use App\Modules\Reporting\Application\Queries\TopProducts;
use App\Modules\Reporting\Domain\Granularity;
use App\Modules\Reporting\Domain\InvalidReportPeriod;
use App\Modules\Reporting\Domain\ReportPeriod;
use App\Shared\Domain\Money\Currency;
use App\Shared\Domain\Money\Money;
use App\Shared\Infrastructure\OpenApi\ProblemResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reports read the read models (sales, top products) or the ledger (ledger
 * summary), never the transactional tables, and are cached per tenant for
 * up to five minutes; any money event of the tenant refreshes them sooner.
 * Days are UTC calendar days; "to" is included.
 */
final class ReportController
{
    /**
     * GET /reports/sales?from=2026-11-01&to=2026-11-30&group_by=day|week|month&currency=EUR
     */
    #[ProblemResponse(InvalidReportPeriod::class)]
    public function sales(Request $request, SalesReport $report): JsonResponse
    {
        $request->validate([
            ...self::periodRules(),
            'group_by' => ['sometimes', Rule::enum(Granularity::class)],
            'currency' => ['sometimes', Rule::enum(Currency::class)],
        ]);

        $period = $this->period($request);
        $granularity = $request->enum('group_by', Granularity::class) ?? Granularity::Day;
        $currency = $request->enum('currency', Currency::class);

        $rows = array_map(static function (array $row): array {
            $money = self::money($row['currency']);

            return [
                'period' => $row['period'],
                'currency' => $row['currency'],
                'orders_count' => $row['orders_count'],
                'gross' => $money($row['gross_minor']),
                'cancelled' => $money($row['cancelled_minor']),
                'refunds' => $money($row['refunds_minor']),
                'net' => $money($row['net_minor']),
            ];
        }, $report($period, $granularity, $currency));

        return new JsonResponse([
            'data' => $rows,
            'meta' => [...$period->toArray(), 'group_by' => $granularity->value, 'currency' => $currency?->value],
        ]);
    }

    /**
     * GET /reports/top-products?from=…&to=…&currency=USD&by=revenue|units&limit=10
     */
    #[ProblemResponse(InvalidReportPeriod::class)]
    public function topProducts(Request $request, TopProducts $report): JsonResponse
    {
        $request->validate([
            ...self::periodRules(),
            'currency' => ['required', Rule::enum(Currency::class)],
            'by' => ['sometimes', Rule::in(['revenue', 'units'])],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $period = $this->period($request);
        $currency = $request->enum('currency', Currency::class) ?? Currency::USD;
        $by = $request->string('by', 'revenue')->value() === 'units' ? 'units' : 'revenue';

        $rows = array_map(static fn (array $row): array => [
            'variant_id' => $row['variant_id'],
            'sku' => $row['sku'],
            'name' => $row['name'],
            'currency' => $row['currency'],
            'orders_count' => $row['orders_count'],
            'units' => $row['units'],
            'revenue' => self::money($row['currency'])($row['revenue_minor']),
        ], $report($period, $currency, $by, $request->integer('limit', 10)));

        return new JsonResponse([
            'data' => $rows,
            'meta' => [...$period->toArray(), 'currency' => $currency->value, 'by' => $by],
        ]);
    }

    /**
     * GET /reports/ledger-summary?from=…&to=…
     */
    #[ProblemResponse(InvalidReportPeriod::class)]
    public function ledgerSummary(Request $request, LedgerSummary $report): JsonResponse
    {
        $request->validate(self::periodRules());
        $period = $this->period($request);

        $rows = array_map(static function (array $row): array {
            $currency = (string) $row['currency'];
            $money = self::money($currency);
            $figures = ['currency' => $currency];

            foreach ($row as $field => $value) {
                if (str_ends_with($field, '_minor')) {
                    $figures[substr($field, 0, -6)] = $money((int) $value);
                }
            }

            return $figures;
        }, $report($period));

        return new JsonResponse(['data' => $rows, 'meta' => $period->toArray()]);
    }

    /**
     * @return array<string, list<string>>
     */
    public static function periodRules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    private function period(Request $request): ReportPeriod
    {
        return ReportPeriod::between($request->string('from')->value(), $request->string('to')->value());
    }

    /**
     * @return callable(int): string
     */
    private static function money(string $currency): callable
    {
        $unit = Currency::from($currency);

        return static fn (int $minor): string => Money::of($minor, $unit)->toDecimal();
    }
}
