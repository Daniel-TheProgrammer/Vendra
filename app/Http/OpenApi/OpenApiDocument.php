<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

/**
 * Where the published OpenAPI document lives: written by openapi:generate,
 * served at /docs/openapi.yaml, read by the contract tests.
 */
final class OpenApiDocument
{
    public const PATH = 'docs/openapi.yaml';
}
