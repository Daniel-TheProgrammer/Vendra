<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Application;

use App\Shared\Application\Query\Sort;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SortTest extends TestCase
{
    private const ALLOWED = ['created_at', 'placed_at', 'number', 'name'];

    #[Test]
    public function it_reads_fields_and_directions_in_order(): void
    {
        $sort = Sort::parse('-placed_at, number', self::ALLOWED);

        self::assertSame([
            ['field' => 'placed_at', 'descending' => true],
            ['field' => 'number', 'descending' => false],
        ], $sort->fields);
        self::assertSame('-placed_at,number', $sort->toString());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'unknown field' => ['total', 'Cannot sort by "total". Sortable fields: created_at, placed_at, number, name.'];
        yield 'empty part' => ['name,', 'Cannot sort by "". Sortable fields: created_at, placed_at, number, name.'];
        yield 'field twice' => ['name,-name', '"name" is listed twice.'];
        yield 'too many' => ['created_at,placed_at,number,name', 'Sort by at most 3 fields.'];
        yield 'double minus' => ['--name', 'Cannot sort by "-name".'];
    }

    #[Test]
    #[DataProvider('invalid')]
    public function it_refuses_what_it_cannot_honour(string $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Sort::parse($value, self::ALLOWED);
    }
}
