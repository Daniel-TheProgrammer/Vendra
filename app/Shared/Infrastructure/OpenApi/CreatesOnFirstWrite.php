<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\OpenApi;

use Attribute;

/**
 * Marks a PUT that creates its resource when it does not exist yet. It then
 * answers 201 (RFC 9110 §9.3.4) and otherwise 200, both with the same body;
 * the OpenAPI document lists both.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class CreatesOnFirstWrite {}
