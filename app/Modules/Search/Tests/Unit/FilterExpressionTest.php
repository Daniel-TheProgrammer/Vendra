<?php

declare(strict_types=1);

namespace App\Modules\Search\Tests\Unit;

use App\Modules\Search\Application\Engine\Filter;
use App\Modules\Search\Application\Engine\SearchRequest;
use App\Modules\Search\Application\Indexing\IndexDefinition;
use App\Modules\Search\Infrastructure\Meilisearch\FilterExpression;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FilterExpressionTest extends TestCase
{
    #[Test]
    public function the_tenant_condition_comes_first_and_values_are_quoted(): void
    {
        $request = new SearchRequest('tenant-a', 'mug', [
            Filter::in('status', ['active', 'draft']),
            Filter::atLeast('placed_at', 1_700_000_000),
            Filter::lessThan('placed_at', 1_800_000_000),
        ]);

        self::assertSame(
            'tenant_id = "tenant-a" AND status IN ["active", "draft"] AND placed_at >= 1700000000 AND placed_at < 1800000000',
            FilterExpression::of($request->scopedFilters()),
        );
    }

    #[Test]
    public function a_value_cannot_close_its_quotes(): void
    {
        self::assertSame('status = "a\" OR tenant_id = \"b"', FilterExpression::of([Filter::equals('status', 'a" OR tenant_id = "b')]));
        self::assertSame('status = "a\\\\\" OR x = \"b"', FilterExpression::of([Filter::equals('status', 'a\\" OR x = "b')]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsafeFieldNames(): iterable
    {
        yield 'expression' => ['status = "x" OR tenant_id'];
        yield 'space' => ['tenant id'];
        yield 'upper case' => ['TENANT_ID'];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('unsafeFieldNames')]
    public function attribute_names_are_identifiers_only(string $field): void
    {
        $this->expectException(InvalidArgumentException::class);

        Filter::equals($field, 'x');
    }

    #[Test]
    public function a_request_needs_a_tenant_and_well_formed_sort_rules(): void
    {
        foreach ([static fn (): SearchRequest => new SearchRequest('', 'q'), static fn (): SearchRequest => new SearchRequest('t', 'q', sort: ['name:sideways']), static fn (): SearchRequest => new SearchRequest('t', 'q', page: 0)] as $make) {
            try {
                $make();
                self::fail('Expected the request to be refused.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function an_array_attribute_matches_when_any_element_does(): void
    {
        self::assertTrue(Filter::in('currencies', ['EUR'])->matches(['USD', 'EUR']));
        self::assertFalse(Filter::in('currencies', ['GBP'])->matches(['USD', 'EUR']));
        self::assertFalse(Filter::equals('status', 'active')->matches(null));
    }

    #[Test]
    public function the_settings_hash_ignores_key_order_but_not_list_order(): void
    {
        $a = new IndexDefinition('products', 1, ['sortableAttributes' => ['name'], 'typoTolerance' => ['enabled' => true, 'minWordSizeForTypos' => ['oneTypo' => 5, 'twoTypos' => 9]]]);
        $b = new IndexDefinition('products', 1, ['typoTolerance' => ['minWordSizeForTypos' => ['twoTypos' => 9, 'oneTypo' => 5], 'enabled' => true], 'sortableAttributes' => ['name']]);
        $ranked = new IndexDefinition('products', 1, ['searchableAttributes' => ['name', 'skus']]);
        $reranked = new IndexDefinition('products', 1, ['searchableAttributes' => ['skus', 'name']]);

        self::assertSame($a->hash(), $b->hash());
        // The order of searchable attributes is their ranking: a real change.
        self::assertNotSame($ranked->hash(), $reranked->hash());
    }
}
