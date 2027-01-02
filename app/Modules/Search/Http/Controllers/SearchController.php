<?php

declare(strict_types=1);

namespace App\Modules\Search\Http\Controllers;

use App\Modules\Catalog\Domain\ProductStatus;
use App\Modules\Orders\Domain\OrderStatus;
use App\Modules\Search\Application\Engine\SearchResult;
use App\Modules\Search\Application\Queries\SearchOrders;
use App\Modules\Search\Application\Queries\SearchProducts;
use App\Modules\Search\Domain\SearchUnavailable;
use App\Shared\Domain\Money\Currency;
use App\Shared\Infrastructure\Http\Rfc3339;
use App\Shared\Infrastructure\OpenApi\ProblemResponse;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Search answers from the search index, which trails the database by the
 * time an event takes to be indexed (normally well under a second). Hits
 * carry ids and the fields worth listing; fetch the resource itself for the
 * authoritative state.
 */
final class SearchController
{
    public const MAX_PER_PAGE = 100;

    /**
     * GET /search/products?q=mug&status=active,draft&currency=USD&sort=-updated_at&page=1&per_page=20
     */
    #[ProblemResponse(SearchUnavailable::class)]
    public function products(Request $request, SearchProducts $search): JsonResponse
    {
        $request->validate($this->commonRules(SearchProducts::SORTS));

        $result = $search(
            query: $request->string('q')->trim()->value(),
            statuses: $this->enumList($request, 'status', ProductStatus::class),
            currencies: $this->enumList($request, 'currency', Currency::class),
            sort: $this->sort($request),
            page: $request->integer('page', 1),
            perPage: $request->integer('per_page', 20),
        );

        return $this->respond($request, $result, ['updated_at']);
    }

    /**
     * GET /search/orders?q=ada@example.com&status=paid&currency=EUR&placed_from=…&placed_to=…&sort=-placed_at
     */
    #[ProblemResponse(SearchUnavailable::class)]
    public function orders(Request $request, SearchOrders $search): JsonResponse
    {
        $request->validate([
            ...$this->commonRules(SearchOrders::SORTS),
            'placed_from' => ['sometimes', ...Rfc3339::rules()],
            'placed_to' => ['sometimes', ...Rfc3339::rules()],
        ]);

        $result = $search(
            query: $request->string('q')->trim()->value(),
            statuses: $this->enumList($request, 'status', OrderStatus::class),
            currencies: $this->enumList($request, 'currency', Currency::class),
            placedFrom: $this->instant($request, 'placed_from'),
            placedTo: $this->instant($request, 'placed_to'),
            sort: $this->sort($request),
            page: $request->integer('page', 1),
            perPage: $request->integer('per_page', 20),
        );

        return $this->respond($request, $result, ['placed_at']);
    }

    /**
     * Static and validated in the action itself, so the OpenAPI generator
     * documents these parameters.
     *
     * @param  list<string>  $sorts
     * @return array<string, list<mixed>>
     */
    private function commonRules(array $sorts): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:200'],
            'status' => ['sometimes', 'string', 'max:200'],
            'currency' => ['sometimes', 'string', 'max:200'],
            'sort' => ['sometimes', 'string', Rule::in([...$sorts, ...array_map(static fn (string $sort): string => '-'.$sort, $sorts)])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * A comma-separated list of enum values: "paid,fulfilled".
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return list<T>
     */
    private function enumList(Request $request, string $parameter, string $enum): array
    {
        if (! $request->filled($parameter)) {
            return [];
        }

        $values = [];

        foreach (explode(',', $request->string($parameter)->value()) as $raw) {
            $value = $enum::tryFrom(trim($raw));

            if ($value === null) {
                $allowed = implode(', ', array_map(static fn (BackedEnum $case): string => (string) $case->value, $enum::cases()));

                throw ValidationException::withMessages([$parameter => [sprintf('"%s" is not one of: %s.', trim($raw), $allowed)]]);
            }

            $values[$value->value] = $value;
        }

        return array_values($values);
    }

    /**
     * "-placed_at" sorts descending, "placed_at" ascending; none ranks by relevance.
     *
     * @return list<string>
     */
    private function sort(Request $request): array
    {
        if (! $request->filled('sort')) {
            return [];
        }

        $sort = $request->string('sort')->value();

        return str_starts_with($sort, '-') ? [substr($sort, 1).':desc'] : [$sort.':asc'];
    }

    private function instant(Request $request, string $parameter): ?CarbonImmutable
    {
        return $request->filled($parameter) ? Rfc3339::parse($request->string($parameter)->value()) : null;
    }

    /**
     * @param  list<string>  $timestamps  hit attributes held as Unix seconds, rendered as RFC 3339
     */
    private function respond(Request $request, SearchResult $result, array $timestamps): JsonResponse
    {
        $hits = array_map(static function (array $hit) use ($timestamps): array {
            foreach ($timestamps as $attribute) {
                if (is_int($hit[$attribute] ?? null)) {
                    $hit[$attribute] = CarbonImmutable::createFromTimestampUTC($hit[$attribute])->toIso8601ZuluString();
                }
            }

            return $hit;
        }, $result->hits);

        return new JsonResponse([
            'data' => $hits,
            'meta' => [
                'query' => $request->string('q')->trim()->value(),
                'page' => $result->page,
                'per_page' => $result->perPage,
                'total' => $result->totalHits,
                'total_pages' => $result->totalPages(),
                'facets' => (object) $result->facets,
                'processing_time_ms' => $result->processingTimeMs,
            ],
        ]);
    }
}
