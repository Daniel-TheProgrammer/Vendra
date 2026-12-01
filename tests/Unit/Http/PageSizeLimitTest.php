<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\OpenApi\OpenApiDocument;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * No list can be asked for in one page large enough to exhaust the server
 * (docs/security-checklist.md, API4). The document is generated from the
 * validation rules, so it states what the API enforces.
 */
final class PageSizeLimitTest extends TestCase
{
    private const LARGEST_PAGE = 100;

    #[Test]
    public function every_paginated_list_caps_its_page_size(): void
    {
        /** @var array{paths: array<string, array<string, array{parameters?: list<array<string, mixed>>}>>} $document */
        $document = Yaml::parseFile(dirname(__DIR__, 3).'/'.OpenApiDocument::PATH);
        $lists = 0;

        foreach ($document['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                foreach ($operation['parameters'] ?? [] as $parameter) {
                    if (($parameter['name'] ?? null) !== 'per_page') {
                        continue;
                    }

                    $lists++;
                    $maximum = is_array($parameter['schema'] ?? null) ? ($parameter['schema']['maximum'] ?? null) : null;

                    self::assertIsInt($maximum, sprintf('%s %s: per_page has no maximum', strtoupper($method), $path));
                    self::assertLessThanOrEqual(self::LARGEST_PAGE, $maximum, sprintf('%s %s', strtoupper($method), $path));
                }
            }
        }

        self::assertGreaterThan(0, $lists);
    }
}
